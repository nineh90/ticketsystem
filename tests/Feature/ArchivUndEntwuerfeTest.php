<?php

namespace Tests\Feature;

use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Filament\Kunde\Resources\Anliegen\AnliegenResource;
use App\Filament\Kunde\Resources\Anliegen\Pages\ListAnliegen;
use App\Filament\Kunde\Resources\Anliegen\Pages\ViewAnliegen;
use App\Filament\Resources\Tickets\Pages\ListTickets;
use App\Filament\Resources\Tickets\Pages\ViewTicket;
use App\Filament\Resources\Tickets\TicketResource;
use App\Livewire\Ticketverlauf;
use App\Models\Comment;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Archiv und Antwort-Entwürfe im Deck (NID-65, Schritte 7 und 8).
 *
 * Die MCP-Seite steht in SunnyMcpTest.
 */
class ArchivUndEntwuerfeTest extends TestCase
{
    use RefreshDatabase;

    private User $nils;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nils = User::factory()->create(['name' => 'Nils', 'rolle' => Rolle::Admin, 'aktiv' => true, 'panel_zugang' => true]);
        $this->actingAs($this->nils);
        Filament::setCurrentPanel('admin');
    }

    /** @return array{0: Ticket, 1: User} */
    private function kundenticket(): array
    {
        $kunde = Customer::factory()->create(['kuerzel' => 'KEF']);
        $ticket = Ticket::factory()
            ->for(Project::factory()->for($kunde, 'customer')->create(['kunden_sichtbar' => true]))
            ->create(['quelle' => Quelle::Kunde, 'titel' => 'Formular kaputt']);
        $zugang = User::factory()->create([
            'rolle' => Rolle::Kunde, 'panel_zugang' => true, 'aktiv' => true, 'customer_id' => $kunde->id, 'passwort_wechseln' => false,
        ]);

        return [$ticket, $zugang];
    }

    public function test_archivieren_und_zurueckholen_auf_der_ticketseite(): void
    {
        [$ticket] = $this->kundenticket();
        $anderes = Ticket::factory()->create(['titel' => 'Bleibt stehen']);

        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->callAction('archivieren', data: ['grund' => 'Hat sich erledigt'])
            ->assertHasNoActionErrors();

        $ticket = Ticket::mitArchiv()->find($ticket->id);
        $this->assertTrue($ticket->istArchiviert());

        // Weg aus der Liste, aber über den Filter da.
        Livewire::test(ListTickets::class)
            ->assertCanSeeTableRecords([$anderes])
            ->assertCanNotSeeTableRecords([$ticket])
            ->filterTable('archiv', true)
            ->assertCanSeeTableRecords([$ticket])
            ->assertCanNotSeeTableRecords([$anderes]);

        // Die Seite öffnet sich weiter, mit Hinweis und Knopf zum Zurückholen.
        $this->get(TicketResource::getUrl('view', ['record' => $ticket]))
            ->assertOk()
            ->assertSee('Hat sich erledigt');

        Livewire::test(ViewTicket::class, ['record' => $ticket->getKey()])
            ->assertActionHidden('archivieren')
            ->callAction('zurueckholen');

        $this->assertFalse($ticket->fresh()->istArchiviert());
        $this->assertNull($ticket->fresh()->archiv_grund);
    }

    public function test_der_kunde_sieht_archivierte_tickets_nicht(): void
    {
        [$ticket, $zugang] = $this->kundenticket();
        $ticket->archivieren($this->nils, 'Weg damit');

        $this->assertFalse($zugang->can('view', Ticket::mitArchiv()->find($ticket->id)));

        $this->actingAs($zugang, 'kunde');
        Filament::setCurrentPanel('kunde');
        // Vorher sichtbar (vom Kunden gemeldet), jetzt nicht mehr.
        Livewire::test(ListAnliegen::class)->assertCanNotSeeTableRecords([Ticket::mitArchiv()->find($ticket->id)]);

        $this->assertNull(AnliegenResource::resolveRecordRouteBinding($ticket->getKey()));
        Livewire::test(ViewAnliegen::class, ['record' => $ticket->getKey()])->assertNotFound();
    }

    public function test_entwurf_steht_markiert_im_verlauf_und_nur_autor_oder_admin_gibt_frei(): void
    {
        [$ticket, $zugang] = $this->kundenticket();
        $entwurf = Comment::alsEntwurf(['ticket_id' => $ticket->id, 'user_id' => $this->nils->id, 'body' => 'Hallo, ist behoben.']);

        // Im Kundenbereich steht er nicht.
        $this->assertSame(0, $ticket->comments()->fuerKunden()->count());

        // Ein Mitarbeiter, der nicht Autor ist, darf nicht freigeben.
        $kevin = User::factory()->create(['rolle' => Rolle::Mitarbeiter, 'aktiv' => true, 'panel_zugang' => true]);
        $this->assertFalse($kevin->can('freigeben', $entwurf));
        $this->assertFalse($zugang->can('freigeben', $entwurf));
        $this->assertTrue($this->nils->can('freigeben', $entwurf));

        // Bearbeiten vor der Freigabe geht wie bei jedem eigenen Kommentar.
        Livewire::test(Ticketverlauf::class, ['ticket' => $ticket])
            ->assertSee('wartet auf Freigabe')
            ->assertSee('Freigeben')
            ->call('bearbeiten', $entwurf->id)
            ->set('bearbeitetText', 'Hallo, das Formular ist behoben.')
            ->call('speichern')
            ->call('freigeben', $entwurf->id);

        $entwurf->refresh();
        $this->assertSame('Hallo, das Formular ist behoben.', $entwurf->body);
        $this->assertFalse($entwurf->ist_intern);
        $this->assertNotNull($entwurf->freigegeben_at);

        // Ein zweites Mal geht nicht.
        $this->assertFalse($this->nils->can('freigeben', $entwurf));
        defer()->invoke();
        $this->assertSame(1, $zugang->notifications()->count());
    }
}
