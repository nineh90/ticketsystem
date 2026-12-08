<?php

namespace Tests\Feature;

use App\Enums\Rolle;
use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Filament\Resources\Customers\RelationManagers\WiedervorlagenRelationManager as AmKunden;
use App\Filament\Resources\Tickets\Pages\ViewTicket;
use App\Filament\Resources\Tickets\RelationManagers\WiedervorlagenRelationManager as AmTicket;
use App\Filament\Resources\Tickets\TicketResource;
use App\Filament\Resources\Wiedervorlagen\Pages\ListWiedervorlagen;
use App\Filament\Resources\Wiedervorlagen\WiedervorlageResource;
use App\Filament\Widgets\FaelligeWiedervorlagen;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\User;
use App\Models\Wiedervorlage;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Wiedervorlagen im Deck (NID-65): Liste, Reiter an Kunde und Ticket, die
 * Karte auf der Wache — und dass Kunden davon nichts sehen.
 *
 * Die MCP-Seite steht in SunnyMcpTest.
 */
class WiedervorlagenTest extends TestCase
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

    public function test_liste_zeigt_offene_mit_faelligen_oben(): void
    {
        $kunde = Customer::factory()->create(['name' => 'Kein Einzelfall']);
        $spaeter = Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today()->addDays(5), 'notiz' => 'Später']);
        $ueberfaellig = Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today()->subDays(2), 'notiz' => 'Überfällig']);
        $heute = Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today(), 'notiz' => 'Heute']);
        $erledigt = Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today()->subDay(), 'notiz' => 'Erledigt']);
        $erledigt->erledigen($this->nils);

        Livewire::test(ListWiedervorlagen::class)
            ->assertOk()
            ->assertCanSeeTableRecords([$ueberfaellig, $heute, $spaeter], inOrder: true)
            ->assertCanNotSeeTableRecords([$erledigt]);

        $this->get(WiedervorlageResource::getUrl('index'))->assertOk()->assertSee('Wiedervorlagen');
    }

    public function test_anlegen_erledigen_verschieben_im_deck(): void
    {
        $kunde = Customer::factory()->create(['kuerzel' => 'KEF']);
        $ticket = Ticket::factory()->for(Project::factory()->for($kunde, 'customer'))->create();

        Livewire::test(ListWiedervorlagen::class)
            ->callAction('create', data: [
                'datum' => today()->addDays(10)->toDateString(),
                'customer_id' => $kunde->id,
                'ticket_id' => $ticket->id,
                'notiz' => 'AN-269 Förderantrag nachfragen',
                'link' => 'https://my.sevdesk.de/fi/edit/type/AN/id/269',
            ])
            ->assertHasNoActionErrors();

        $wv = Wiedervorlage::sole();
        $this->assertSame($ticket->id, $wv->ticket_id);
        $this->assertSame($this->nils->id, $wv->erstellt_von);
        $this->assertNull($wv->quelle);

        Livewire::test(ListWiedervorlagen::class)
            ->callTableAction('verschieben', $wv, data: ['datum' => today()->addDays(20)->toDateString(), 'notiz' => 'Bescheid kommt später'])
            ->assertHasNoTableActionErrors();

        $wv->refresh();
        $this->assertTrue($wv->datum->isSameDay(today()->addDays(20)));
        $this->assertStringContainsString('verschoben von', $wv->verlauf);
        $this->assertStringContainsString('Bescheid kommt später', $wv->verlauf);

        Livewire::test(ListWiedervorlagen::class)
            ->callTableAction('erledigen', $wv, data: ['notiz' => 'bewilligt'])
            ->assertHasNoTableActionErrors();

        $wv->refresh();
        $this->assertTrue($wv->istErledigt());
        $this->assertSame($this->nils->id, $wv->erledigt_von);
        $this->assertStringContainsString('erledigt (Nils): bewilligt', $wv->verlauf);
    }

    public function test_reiter_am_kunden_zeigt_auch_die_am_ticket(): void
    {
        $kunde = Customer::factory()->create();
        $ticket = Ticket::factory()->for(Project::factory()->for($kunde, 'customer'))->create();
        $amKunden = Wiedervorlage::factory()->for($kunde, 'customer')->create(['notiz' => 'Direkt']);
        $amTicket = Wiedervorlage::factory()->create(['customer_id' => $kunde->id, 'ticket_id' => $ticket->id, 'notiz' => 'Am Ticket']);
        $fremd = Wiedervorlage::factory()->create(['notiz' => 'Fremd']);

        Livewire::test(AmKunden::class, ['ownerRecord' => $kunde, 'pageClass' => ViewCustomer::class])
            ->assertOk()
            ->assertCanSeeTableRecords([$amKunden, $amTicket])
            ->assertCanNotSeeTableRecords([$fremd]);

        Livewire::test(AmTicket::class, ['ownerRecord' => $ticket, 'pageClass' => ViewTicket::class])
            ->assertOk()
            ->assertCanSeeTableRecords([$amTicket])
            ->assertCanNotSeeTableRecords([$amKunden, $fremd])
            ->callAction(TestAction::make('create')->table(), data: [
                'datum' => today()->addDay()->toDateString(),
                'notiz' => 'Nochmal anrufen',
            ])
            ->assertHasNoActionErrors();

        $neu = Wiedervorlage::where('notiz', 'Nochmal anrufen')->sole();
        $this->assertSame($ticket->id, $neu->ticket_id);
        $this->assertSame($kunde->id, $neu->customer_id);

        // Die ganzen Seiten bauen sich mit dem neuen Reiter auf.
        $this->get(CustomerResource::getUrl('view', ['record' => $kunde]))->assertOk()->assertSee('Wiedervorlagen');
        $this->get(TicketResource::getUrl('view', ['record' => $ticket]))->assertOk()->assertSee('Wiedervorlagen');
        $this->get('/')->assertOk();
    }

    public function test_wache_zeigt_faellige_eigene(): void
    {
        $kunde = Customer::factory()->create(['name' => 'Kein Einzelfall']);
        $kevin = User::factory()->create(['rolle' => Rolle::Mitarbeiter, 'aktiv' => true]);

        Livewire::test(FaelligeWiedervorlagen::class)->assertForbidden();

        Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today()->addDays(3), 'notiz' => 'Noch nicht dran']);
        Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today()->subDay(), 'notiz' => 'Förderantrag', 'erstellt_von' => $this->nils->id]);
        Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today(), 'notiz' => 'Von Kevin', 'erstellt_von' => $kevin->id]);

        Livewire::test(FaelligeWiedervorlagen::class)
            ->assertOk()
            ->assertSee('Förderantrag')
            ->assertSee('überfällig')
            ->assertDontSee('Noch nicht dran')
            ->assertDontSee('Von Kevin');

        $this->assertSame('2', WiedervorlageResource::getNavigationBadge());
    }

    public function test_mitarbeiter_sieht_nur_die_seiner_kunden(): void
    {
        $kevin = User::factory()->create(['rolle' => Rolle::Mitarbeiter, 'aktiv' => true, 'panel_zugang' => true]);
        $seiner = Customer::factory()->create();
        $seiner->mitarbeiter()->attach($kevin);
        $meine = Wiedervorlage::factory()->for($seiner, 'customer')->create();
        $fremde = Wiedervorlage::factory()->create();

        $this->actingAs($kevin);

        Livewire::test(ListWiedervorlagen::class)
            ->assertCanSeeTableRecords([$meine])
            ->assertCanNotSeeTableRecords([$fremde]);

        $this->assertFalse($kevin->can('update', $fremde));
    }

    public function test_kunden_sehen_wiedervorlagen_nie(): void
    {
        $kunde = Customer::factory()->create();
        $zugang = User::factory()->create(['rolle' => Rolle::Kunde, 'panel_zugang' => true, 'aktiv' => true, 'customer_id' => $kunde->id]);
        $wv = Wiedervorlage::factory()->for($kunde, 'customer')->create(['datum' => today()]);

        $this->assertSame(0, Wiedervorlage::query()->sichtbarFuer($zugang)->count());
        $this->assertFalse($zugang->can('view', $wv));
        $this->assertFalse($zugang->can('viewAny', Wiedervorlage::class));

        $this->actingAs($zugang);
        $this->assertFalse(WiedervorlageResource::canAccess());
        $this->get('/wiedervorlagen')->assertStatus(403);
        $this->get('/kunde/wiedervorlagen')->assertNotFound();
    }
}
