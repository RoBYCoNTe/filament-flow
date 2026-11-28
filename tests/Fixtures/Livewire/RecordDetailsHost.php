<?php

namespace RoBYCoNTe\FilamentFlow\Tests\Fixtures\Livewire;

use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;
use RoBYCoNTe\FilamentFlow\Infolists\Components\AssignmentSummaryEntry;
use RoBYCoNTe\FilamentFlow\Infolists\Components\OpenRequestsEntry;
use RoBYCoNTe\FilamentFlow\Infolists\Components\TransitionTimeline;
use RoBYCoNTe\FilamentFlow\Tests\Fixtures\Models\Order;

/**
 * A page that draws the entries of the package over one record, to read what a person sees.
 */
class RecordDetailsHost extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    public int $orderId;

    public function mount(int $orderId): void
    {
        $this->orderId = $orderId;
    }

    public function details(Schema $schema): Schema
    {
        return $schema
            ->record(Order::query()->findOrFail($this->orderId))
            ->components([
                TransitionTimeline::make('timeline'),
                OpenRequestsEntry::make('requests'),
                AssignmentSummaryEntry::make('assignments'),
            ]);
    }

    public function render(): string
    {
        return '<div>{{ $this->details }}</div>';
    }
}
