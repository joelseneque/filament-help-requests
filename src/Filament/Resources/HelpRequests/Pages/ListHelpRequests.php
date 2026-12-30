<?php

namespace Joelseneque\HelpRequests\Filament\Resources\HelpRequests\Pages;

use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Joelseneque\HelpRequests\Filament\Resources\HelpRequests\HelpRequestResource;
use Joelseneque\HelpRequests\HelpRequests;
use Joelseneque\HelpRequests\Models\HelpRequest;
use Joelseneque\HelpRequests\Support\RequestOrder;

class ListHelpRequests extends ListRecords
{
    protected static string $resource = HelpRequestResource::class;

    /** @var array<int, int>|null */
    private ?array $orderPlaces = null;

    public function table(Table $table): Table
    {
        $table = parent::table($table);

        if (HelpRequests::orderedCategory() === null) {
            return $table;
        }

        return $table
            ->columns([
                TextColumn::make('feature_position')
                    ->label('Order')
                    // The place, not the stored position, which can have gaps.
                    ->state(fn (HelpRequest $record): ?int => $this->orderPlaces()[$record->id] ?? null)
                    ->placeholder('—')
                    ->visible(fn (): bool => $this->isOrderedTab()),
                ...array_values($table->getColumns()),
            ])
            ->reorderable('feature_position', fn (): bool => $this->isOrderedTab() && HelpRequests::canOrder(auth()->user()))
            ->reorderRecordsTriggerAction(fn (Action $action, bool $isReordering): Action => $action
                ->button()
                ->label($isReordering ? 'Done ordering' : 'Set order'))
            ->paginatedWhileReordering(false)
            ->modifyQueryUsing(fn (Builder $query): Builder => $this->isTableReordering() ? RequestOrder::waiting($query) : $query);
    }

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        $category = HelpRequests::orderedCategory();

        if ($category === null) {
            return [];
        }

        return [
            'all' => Tab::make('All'),
            'features' => Tab::make(Str::plural((string) HelpRequests::categoryLabel($category)))
                ->modifyQueryUsing(fn (Builder $query): Builder => $this->inOrder($query->where('category', $category))),
        ];
    }

    /**
     * Filament would number whatever keys the browser sends from 1; this moves
     * only the waiting ones, among the positions they already held.
     *
     * @param  array<int|string>  $order
     */
    public function reorderTable(array $order, int|string|null $draggedRecordKey = null): void
    {
        if (! $this->getTable()->isReorderable()) {
            return;
        }

        RequestOrder::reorder($order);

        $this->orderPlaces = null;
        $this->flushCachedTableRecords();
    }

    /**
     * Being worked on first, then the waiting ones in order, then finished
     * ones, unless somebody picked a column to sort by.
     *
     * @param  Builder<HelpRequest>  $query
     * @return Builder<HelpRequest>
     */
    private function inOrder(Builder $query): Builder
    {
        if (filled($this->getTableSortColumn()) || $this->isTableReordering()) {
            return $query;
        }

        return $query
            ->orderByRaw("case status when 'in_progress' then 0 when 'open' then 1 else 2 end")
            ->orderByRaw("case when status = 'open' then feature_position end");
    }

    private function isOrderedTab(): bool
    {
        return $this->activeTab === 'features';
    }

    /**
     * @return array<int, int>
     */
    private function orderPlaces(): array
    {
        return $this->orderPlaces ??= RequestOrder::places();
    }
}
