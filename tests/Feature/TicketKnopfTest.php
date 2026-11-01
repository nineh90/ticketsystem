<?php

namespace Tests\Feature;

use App\Enums\Rolle;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Der Knopf "Neues Ticket" in der Kopfzeile (NID-42). */
class TicketKnopfTest extends TestCase
{
    use RefreshDatabase;

    public function test_mitarbeiter_sehen_den_knopf_auf_jeder_seite(): void
    {
        $mitarbeiter = User::factory()->create(['rolle' => Rolle::Mitarbeiter, 'panel_zugang' => true]);

        foreach (['/', '/tickets', '/betrieb'] as $adresse) {
            $this->actingAs($mitarbeiter)
                ->get($adresse)
                ->assertOk()
                ->assertSee('Neues Ticket')
                ->assertSee('/tickets/create');
        }
    }

    public function test_kunden_sehen_ihn_nicht(): void
    {
        $kunde = User::factory()->create([
            'rolle' => Rolle::Kunde,
            'panel_zugang' => true,
            'customer_id' => Customer::factory()->create()->getKey(),
        ]);

        $this->actingAs($kunde, 'kunde')
            ->get('/kunde')
            ->assertOk()
            ->assertDontSee('Neues Ticket');
    }
}
