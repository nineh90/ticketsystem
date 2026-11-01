<?php

namespace Tests\Feature;

use App\Enums\Rolle;
use App\Filament\Kunde\Resources\Anliegen\Pages\CreateAnliegen;
use App\Filament\Kunde\Resources\Anliegen\Pages\ViewAnliegen;
use App\Filament\Resources\Tickets\Pages\CreateTicket;
use App\Filament\Resources\Tickets\Pages\ViewTicket;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Die Seite, um die es im Ticket geht (NID-41). Kein Pflichtfeld. */
class TicketSeiteTest extends TestCase
{
    use RefreshDatabase;

    private function intern(): void
    {
        $this->actingAs(User::factory()->create(['rolle' => Rolle::Admin, 'panel_zugang' => true]));
        Filament::setCurrentPanel('admin');
    }

    private function kunde(Customer $customer): void
    {
        $this->actingAs(User::factory()->create([
            'rolle' => Rolle::Kunde,
            'panel_zugang' => true,
            'customer_id' => $customer->getKey(),
        ]), 'kunde');
        Filament::setCurrentPanel('kunde');
    }

    /** @param  array<string, string>  $felder */
    private function internAnlegen(array $felder = []): Ticket
    {
        $this->intern();

        Livewire::test(CreateTicket::class)
            ->fillForm([
                'titel' => 'Kontaktformular',
                'project_id' => Project::factory()->create()->getKey(),
                'ticket_status_id' => TicketStatus::factory()->create()->getKey(),
                ...$felder,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        return Ticket::query()->latest('id')->first();
    }

    public function test_intern_mit_seite(): void
    {
        $ticket = $this->internAnlegen(['seite' => 'https://www.beispiel.de/kontakt']);

        $this->assertSame('https://www.beispiel.de/kontakt', $ticket->seite);

        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->assertSee('https://www.beispiel.de/kontakt')
            ->assertSeeHtml('href="https://www.beispiel.de/kontakt"');
    }

    public function test_intern_ohne_seite(): void
    {
        $ticket = $this->internAnlegen();

        $this->assertNull($ticket->seite);

        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->assertDontSee('>Seite<', false);
    }

    public function test_der_kunde_gibt_die_seite_an_und_sieht_sie(): void
    {
        TicketStatus::factory()->create(['sortierung' => 1]);
        $customer = Customer::factory()->create();
        $projekt = Project::factory()->for($customer)->create();
        $this->kunde($customer);

        Livewire::test(CreateAnliegen::class)
            ->fillForm([
                'project_id' => $projekt->getKey(),
                'titel' => 'Text ändern',
                'seite' => 'Startseite',
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $ticket = Ticket::query()->latest('id')->first();

        $this->assertSame('Startseite', $ticket->seite);

        Livewire::test(ViewAnliegen::class, ['record' => $ticket->getKey()])
            ->assertSee('Startseite');
    }

    public function test_der_kunde_kommt_auch_ohne_seite_durch(): void
    {
        TicketStatus::factory()->create(['sortierung' => 1]);
        $customer = Customer::factory()->create();
        $projekt = Project::factory()->for($customer)->create();
        $this->kunde($customer);

        Livewire::test(CreateAnliegen::class)
            ->fillForm(['project_id' => $projekt->getKey(), 'titel' => 'Ohne Seite'])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertNull(Ticket::query()->latest('id')->first()->seite);
    }

    public function test_verlinkt_wird_nur_was_eine_adresse_ist(): void
    {
        $link = fn (?string $seite) => (new Ticket(['seite' => $seite]))->seitenLink();

        $this->assertSame('https://beispiel.de/a?b=1', $link('  https://beispiel.de/a?b=1 '));
        $this->assertSame('https://www.beispiel.de', $link('www.beispiel.de'));
        $this->assertNull($link('Startseite'));
        $this->assertNull($link('javascript:alert(1)'));
        $this->assertNull($link(null));
    }

    public function test_kein_javascript_link_auf_der_seite(): void
    {
        $this->intern();
        $ticket = Ticket::factory()->create(['seite' => 'javascript:alert(1)']);

        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->assertSee('javascript:alert(1)')
            ->assertDontSeeHtml('href="javascript:alert(1)"');
    }
}
