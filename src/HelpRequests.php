<?php

namespace Joelseneque\HelpRequests;

use Closure;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Joelseneque\HelpRequests\Filament\Resources\HelpRequests\HelpRequestResource;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Parley\Parley;
use Symfony\Component\Mime\MimeTypes;

/**
 * App-wide hooks for the help desk.
 *
 * These are static rather than living on the panel plugin because they are
 * needed outside any panel — in queued jobs, the GitHub webhook and console
 * commands. {@see HelpRequestsPlugin} writes into them when the panel boots.
 */
class HelpRequests
{
    /**
     * The category Parley files a question it could not answer under. Never
     * offered in the widget: the request is internal, a note to whoever keeps
     * the help library that an article is missing.
     */
    public const HELP_ARTICLE_CATEGORY = 'help_article';

    protected static ?Closure $authorizeUsing = null;

    protected static ?Closure $authorizeSettingsUsing = null;

    protected static ?Closure $adminRecipientsUsing = null;

    protected static ?Closure $sendNotificationsUsing = null;

    protected static ?Closure $labelsUsing = null;

    protected static ?Closure $authorizeOrderingUsing = null;

    protected static ?Closure $narrowOrderUsing = null;

    protected static ?string $panelId = null;

    /**
     * @var array<string, string>|Closure(): array<string, string>|null
     */
    protected static array|Closure|null $categories = null;

    protected static ?bool $videoLinksEnabled = null;

    /**
     * @param  Closure(Authenticatable $user): bool|null  $callback
     */
    public static function authorizeUsing(?Closure $callback): void
    {
        static::$authorizeUsing = $callback;
    }

    /**
     * @param  Closure(Authenticatable $user): bool|null  $callback
     */
    public static function authorizeSettingsUsing(?Closure $callback): void
    {
        static::$authorizeSettingsUsing = $callback;
    }

    /**
     * @param  Closure(): iterable<Authenticatable>|null  $callback
     */
    public static function resolveAdminRecipientsUsing(?Closure $callback): void
    {
        static::$adminRecipientsUsing = $callback;
    }

    /**
     * Take over delivery of the requester-facing notifications, e.g. to honour
     * per-user preferences or buffer them into a digest.
     *
     * @param  Closure(Authenticatable $user, Notification $notification, string $type, array<string, mixed> $context): void|null  $callback
     */
    public static function sendNotificationsUsing(?Closure $callback): void
    {
        static::$sendNotificationsUsing = $callback;
    }

    /**
     * Choose the labels a request's GitHub issue is created with. They are
     * sent with the request that creates the issue, so anything reacting to
     * the new issue already sees them; labels added later would be too late.
     *
     * @param  Closure(HelpRequest $helpRequest, array<int, string> $defaults): array<int, string>|null  $callback
     */
    public static function labelsUsing(?Closure $callback): void
    {
        static::$labelsUsing = $callback;
    }

    /**
     * The feedback categories offered in the widget. Accepts `key => label`
     * pairs, or a plain list of labels (keys are slugged from them). Pass an
     * empty array to hide the choice; null restores the defaults.
     *
     * @param  array<int|string, string>|Closure(): array<int|string, string>|null  $categories
     */
    public static function useCategories(array|Closure|null $categories): void
    {
        static::$categories = $categories;
    }

    /**
     * @return array<string, string>
     */
    public static function defaultCategories(): array
    {
        return [
            'bug' => 'Bug',
            'feature' => 'Feature',
        ];
    }

    /**
     * Labels for the five categories offered before 2.0, so requests filed
     * under them still read the way they were written.
     *
     * @return array<string, string>
     */
    public static function legacyCategoryLabels(): array
    {
        return [
            'change' => 'Change this',
            'missing' => 'Something missing',
            'broken' => 'Looks broken',
            'confusing' => 'Confusing',
            'works_well' => 'This works well',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function categories(): array
    {
        $categories = static::$categories instanceof Closure
            ? (static::$categories)()
            : (static::$categories ?? static::defaultCategories());

        return collect($categories)
            ->mapWithKeys(fn (string $label, int|string $key): array => [
                is_int($key) ? Str::snake(Str::slug($label, ' ')) : $key => $label,
            ])
            ->all();
    }

    /**
     * The label for a stored category key. A key that is no longer offered
     * still reads sensibly rather than disappearing.
     */
    public static function categoryLabel(?string $key): ?string
    {
        if (blank($key)) {
            return null;
        }

        return static::categories()[$key]
            ?? ($key === static::HELP_ARTICLE_CATEGORY ? 'Help article' : null)
            ?? static::legacyCategoryLabels()[$key]
            ?? Str::headline($key);
    }

    /**
     * What the admin list can be filtered by: the categories offered now, the
     * help article category, and any other key requests are actually stored
     * under, so narrowing the offered list never strands old requests.
     *
     * @return array<string, string>
     */
    public static function categoryFilterOptions(): array
    {
        $stored = HelpRequest::query()
            ->whereNotNull('category')
            ->distinct()
            ->pluck('category')
            ->all();

        return collect(array_keys(static::categories()))
            ->push(static::HELP_ARTICLE_CATEGORY)
            ->merge($stored)
            ->unique()
            ->mapWithKeys(fn (string $key): array => [$key => static::categoryLabel($key)])
            ->all();
    }

    /**
     * Switch the video link field on or off, overriding the config. Null
     * defers to `help-requests.video.enabled`.
     */
    public static function useVideoLinks(?bool $enabled): void
    {
        static::$videoLinksEnabled = $enabled;
    }

    public static function videoLinksEnabled(): bool
    {
        return static::$videoLinksEnabled ?? (bool) config('help-requests.video.enabled', true);
    }

    /**
     * Whether a pasted video link points at an accepted host. Subdomains of an
     * allowed host count (`www.loom.com` for `loom.com`).
     */
    public static function isAllowedVideoUrl(string $url): bool
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($scheme !== 'https' || $host === '') {
            return false;
        }

        $allowed = config('help-requests.video.allowed_hosts', []);

        if ($allowed === []) {
            return true;
        }

        foreach ($allowed as $allowedHost) {
            $allowedHost = strtolower($allowedHost);

            if ($host === $allowedHost || str_ends_with($host, '.'.$allowedHost)) {
                return true;
            }
        }

        return false;
    }

    public static function usePanel(string $panelId): void
    {
        static::$panelId = $panelId;
    }

    public static function panelId(): ?string
    {
        return static::$panelId ?? Filament::getCurrentPanel()?->getId();
    }

    /**
     * @return class-string<Model&Authenticatable>
     */
    public static function userModel(): string
    {
        return config('help-requests.user_model', 'App\\Models\\User');
    }

    /**
     * Whether a user may triage help requests. Defaults to an `isAdmin()`
     * method on the user, then to the configured admin role.
     */
    public static function canManage(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (static::$authorizeUsing) {
            return (bool) (static::$authorizeUsing)($user);
        }

        if (method_exists($user, 'isAdmin')) {
            return (bool) $user->isAdmin();
        }

        if (method_exists($user, 'hasRole')) {
            return (bool) $user->hasRole(config('help-requests.admin_role'));
        }

        return false;
    }

    public static function canManageSettings(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (static::$authorizeSettingsUsing) {
            return (bool) (static::$authorizeSettingsUsing)($user);
        }

        return static::canManage($user);
    }

    /**
     * Who may set the order of the feature requests. Defaults to everyone who
     * can manage requests; they need that anyway to open the list.
     *
     * @param  Closure(Authenticatable $user): bool|null  $callback
     */
    public static function authorizeOrderingUsing(?Closure $callback): void
    {
        static::$authorizeOrderingUsing = $callback;
    }

    public static function canOrder(?Authenticatable $user): bool
    {
        if ($user === null) {
            return false;
        }

        return static::$authorizeOrderingUsing
            ? (bool) (static::$authorizeOrderingUsing)($user)
            : static::canManage($user);
    }

    /**
     * Leave some open requests out of the order, e.g. ones not approved yet.
     *
     * @param  Closure(Builder<HelpRequest> $query): mixed|null  $callback
     */
    public static function narrowOrderUsing(?Closure $callback): void
    {
        static::$narrowOrderUsing = $callback;
    }

    /**
     * @param  Builder<HelpRequest>  $query
     * @return Builder<HelpRequest>
     */
    public static function narrowOrder(Builder $query): Builder
    {
        if (static::$narrowOrderUsing) {
            (static::$narrowOrderUsing)($query);
        }

        return $query;
    }

    /**
     * The category whose requests are kept in an order, or null when ordering
     * is off or the app does not offer that category.
     */
    public static function orderedCategory(): ?string
    {
        $category = config('help-requests.ordering.category', 'feature');

        return config('help-requests.ordering.enabled', true) && array_key_exists($category, static::categories())
            ? $category
            : null;
    }

    /**
     * The name of the GitHub issue field that holds a request's place.
     */
    public static function orderField(): string
    {
        return (string) config('help-requests.ordering.github_field', 'Order');
    }

    /**
     * The users who hear about new requests and requester replies: the
     * configured recipient if they have an account, otherwise everyone with
     * the admin role.
     *
     * @return Collection<int, Model&Authenticatable>
     */
    public static function adminRecipients(): Collection
    {
        if (static::$adminRecipientsUsing) {
            return collect((static::$adminRecipientsUsing)());
        }

        $model = static::userModel();

        if (filled($recipient = config('help-requests.recipient'))) {
            $byEmail = $model::query()->where('email', $recipient)->get();

            if ($byEmail->isNotEmpty()) {
                return $byEmail->toBase();
            }
        }

        if (method_exists($model, 'scopeRole') && filled($role = config('help-requests.admin_role'))) {
            return $model::query()->role($role)->get()->toBase();
        }

        return collect();
    }

    /**
     * Deliver a requester-facing notification, through the app's own hook when
     * one is registered.
     *
     * @param  array<string, mixed>  $context
     */
    public static function notify(Authenticatable $user, Notification $notification, string $type, array $context = []): void
    {
        if (static::$sendNotificationsUsing) {
            (static::$sendNotificationsUsing)($user, $notification, $type, $context);

            return;
        }

        $user->notify($notification);
    }

    /**
     * The labels a new GitHub issue is created with: the saved defaults, or
     * what the app's hook returns, trimmed and without blanks or repeats.
     *
     * A hook that fails falls back to the defaults — a broken hook may cost
     * the labels, never the issue.
     *
     * @param  array<int, string>  $defaults
     * @return array<int, string>
     */
    public static function issueLabels(HelpRequest $helpRequest, array $defaults): array
    {
        if (! static::$labelsUsing) {
            return $defaults;
        }

        try {
            return collect((static::$labelsUsing)($helpRequest, $defaults))
                ->map(fn (mixed $label): string => trim((string) $label))
                ->reject(fn (string $label): bool => $label === '')
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            Log::warning('GitHub issue label hook failed, using the default labels', [
                'help_request_id' => $helpRequest->id,
                'error' => $e->getMessage(),
            ]);

            return $defaults;
        }
    }

    public static function userName(?object $user, string $fallback = 'Unknown'): string
    {
        if ($user === null) {
            return $fallback;
        }

        $name = $user->name
            ?? trim(($user->first_name ?? '').' '.($user->last_name ?? ''));

        return filled($name) ? $name : ($user->email ?? $fallback);
    }

    public static function userFirstName(?object $user, string $fallback = 'there'): string
    {
        if ($user === null) {
            return $fallback;
        }

        $first = $user->first_name ?? Str::before((string) ($user->name ?? ''), ' ');

        return filled($first) ? $first : $fallback;
    }

    public static function appName(): string
    {
        return (string) config('help-requests.branding.name', config('app.name'));
    }

    /**
     * The admin triage page for a request. Filament resource URLs need a
     * panel, which a queued job or webhook does not have — hence the explicit
     * panel id and the path fallback.
     */
    public static function adminUrl(HelpRequest $helpRequest): string
    {
        try {
            return HelpRequestResource::getUrl('view', ['record' => $helpRequest], panel: static::panelId());
        } catch (\Throwable) {
            return url("/admin/help-requests/{$helpRequest->getKey()}");
        }
    }

    /**
     * The page this recipient can actually open the request on.
     *
     * The admin resource would 403 an ordinary requester, so they are sent to
     * the panel home with `?help_request={id}`; the widget renders on every
     * panel page and opens straight onto that thread.
     */
    public static function urlFor(HelpRequest $helpRequest, ?object $recipient): string
    {
        if ($recipient instanceof Authenticatable && static::canManage($recipient)) {
            return static::adminUrl($helpRequest);
        }

        try {
            $home = Filament::getPanel(static::panelId())->getUrl() ?? url('/');
        } catch (\Throwable) {
            $home = url('/');
        }

        return $home.(str_contains($home, '?') ? '&' : '?').'help_request='.$helpRequest->getKey();
    }

    /**
     * File extensions matching `storage.accepted_file_types`. Uploads are
     * checked against these as well as by content: content sniffing reads
     * an HTML page as text/plain, and the stored file keeps its extension,
     * which is what the web server serves it by.
     *
     * @return list<string>
     */
    public static function acceptedExtensions(): array
    {
        $mimeTypes = MimeTypes::getDefault();

        return array_values(array_unique(array_merge(...array_map(
            fn (string $type): array => $mimeTypes->getExtensions($type),
            config('help-requests.storage.accepted_file_types', []),
        ))));
    }

    /**
     * The name an upload is stored under: its original name, reduced to
     * characters that are safe in a URL path and in markdown link text, and
     * short enough for any filesystem. It is also the name shown to people.
     */
    public static function attachmentFileName(string $originalName): string
    {
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        $base = mb_strcut((string) preg_replace('/[^\p{L}\p{N} ._()-]+/u', '-', $base), 0, 100, 'UTF-8');
        $base = trim($base, ' .-') ?: 'file';

        return $extension === '' ? $base : "{$base}.{$extension}";
    }

    /**
     * Restore defaults. Used between tests.
     */
    public static function flush(): void
    {
        static::$authorizeUsing = null;
        static::$authorizeSettingsUsing = null;
        static::$adminRecipientsUsing = null;
        static::$sendNotificationsUsing = null;
        static::$labelsUsing = null;
        static::$authorizeOrderingUsing = null;
        static::$narrowOrderUsing = null;
        static::$panelId = null;
        static::$categories = null;
        static::$videoLinksEnabled = null;

        Parley::flush();
    }
}
