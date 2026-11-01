<?php

namespace Tests\Feature;

use App\Enums\Rolle;
use App\Filament\Auth\Anmeldung;
use App\Models\Customer;
use App\Models\Project;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Nach der Anmeldung im eigenen Bereich landen (NID-40).
 *
 * Läuft die Sitzung bei offenem Tab ab, antwortet der nächste Livewire-Aufruf
 * mit einer Umleitung zur Anmeldung. Für einen POST merkt sich Laravel dabei
 * die vorige Adresse als Ziel, und ohne Referer ist das "/" — der interne
 * Bereich. Am 31.10.2026 hing ein Kundenzugang damit über eine Stunde in
 * einer Schleife: angemeldet, nach /login geschickt, dort als Kundenzugang
 * erkannt, zurück zu /kunde/login, wieder nach /login.
 */
class AnmeldungZielTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORT = 'richtig-richtig-richtig';

    private function kunde(): User
    {
        $kunde = Customer::factory()->create();
        Project::factory()->for($kunde, 'customer')->create(['kunden_sichtbar' => true]);

        return User::factory()->create([
            'rolle' => Rolle::Kunde,
            'panel_zugang' => true,
            'customer_id' => $kunde->id,
            'password' => self::PASSWORT,
        ]);
    }

    private function intern(): User
    {
        return User::factory()->create([
            'rolle' => Rolle::Admin,
            'panel_zugang' => true,
            'password' => self::PASSWORT,
        ]);
    }

    private function anmelden(string $panel, User $nutzer)
    {
        Filament::setCurrentPanel($panel);

        return Livewire::test(Anmeldung::class)
            ->set('data.email', $nutzer->email)
            ->set('data.password', self::PASSWORT)
            ->call('authenticate');
    }

    public function test_der_kunde_landet_nicht_im_internen_bereich(): void
    {
        session(['url.intended' => url('/')]);

        $this->anmelden('kunde', $this->kunde())->assertRedirect(url('/kunde'));
    }

    public function test_ein_ziel_im_kundenbereich_bleibt_erhalten(): void
    {
        session(['url.intended' => url('/kunde/anliegen')]);

        $this->anmelden('kunde', $this->kunde())->assertRedirect(url('/kunde/anliegen'));
    }

    public function test_ein_angemeldeter_kunde_kommt_ueber_die_anmeldeseite_nach_hause(): void
    {
        // Das ist die Schleife: "Zum Kundenbereich" auf der internen Anmeldung
        // führt hierher, und von hier ging es wieder nach "/".
        $this->actingAs($this->kunde(), 'kunde')
            ->withSession(['url.intended' => url('/')])
            ->get('/kunde/login')
            ->assertRedirect(url('/kunde'));
    }

    public function test_intern_gilt_dasselbe_andersherum(): void
    {
        session(['url.intended' => url('/kunde/anliegen')]);

        $this->anmelden('admin', $this->intern())->assertRedirect(url('/'));
    }

    public function test_ein_internes_ziel_bleibt_erhalten(): void
    {
        session(['url.intended' => url('/tickets')]);

        $this->anmelden('admin', $this->intern())->assertRedirect(url('/tickets'));
    }

    public function test_der_kunde_sieht_den_knopf_fuer_ein_neues_anliegen(): void
    {
        $this->actingAs($this->kunde(), 'kunde')
            ->get('/kunde/anliegen')
            ->assertOk()
            ->assertSee('Neues Anliegen')
            ->assertSee('/kunde/anliegen/neu', escape: false);
    }
}
