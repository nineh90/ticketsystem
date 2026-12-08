<?php

namespace Tests\Feature;

use App\Enums\ProjektStatus;
use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Enums\TicketArt;
use App\Mail\Glockenmeldung;
use App\Models\Comment;
use App\Models\Customer;
use App\Models\Postausgang;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Kundenmails als Ticket: POST /api/v1/mails (docs/n8n.md).
 *
 * Die harte Grenze steht in jedem Test: an den Kunden geht nichts, weder
 * Glocke noch Mail noch Postausgang.
 */
class MailEingangTest extends TestCase
{
    use RefreshDatabase;

    private const TOKEN = 'test-token-fuer-n8n';

    private User $nils;

    private Project $eingang;

    protected function setUp(): void
    {
        parent::setUp();

        config(['ticketsystem.api_token' => self::TOKEN, 'ticketsystem.api_token_website' => 'website-token']);
        Mail::fake();

        $this->nils = User::factory()->create(['name' => 'Nils', 'rolle' => Rolle::Admin, 'aktiv' => true]);

        TicketStatus::factory()->create(['slug' => 'backlog', 'name' => 'Backlog', 'sortierung' => 1]);
        TicketStatus::factory()->create(['slug' => TicketStatus::OFFEN, 'name' => 'Offen', 'sortierung' => 2]);
        TicketStatus::factory()->create(['slug' => 'erledigt', 'name' => 'Erledigt', 'sortierung' => 9, 'ist_abschluss' => true]);

        $nid = Customer::factory()->create(['name' => 'Eingang', 'kuerzel' => 'EIN']);
        $this->eingang = Project::factory()->for($nid, 'customer')->create(['slug' => 'anfragen', 'name' => 'Anfragen']);
    }

    /** @param  array<string, mixed>  $daten */
    private function mail(array $daten = [], ?string $token = self::TOKEN): TestResponse
    {
        return $this->withHeaders(['Authorization' => 'Bearer '.$token])->postJson('/api/v1/mails', [
            'message_id' => 'msg-1',
            'thread_id' => 'thr-1',
            'von_email' => 'karla@kef.example',
            'von_name' => 'Karla Kef',
            'betreff' => 'Re: AW: Formular geht nicht',
            'text' => 'Hallo, das Formular schickt nichts ab.',
            'empfangen_am' => '2026-12-09T08:15:00+01:00',
            'kategorie' => 'kunde',
            'zusammenfassung' => 'Kontaktformular sendet nicht.',
            'prioritaet' => 'hoch',
            'frist' => '2026-12-12',
            'gmail_link' => 'https://mail.google.com/mail/u/0/#inbox/thr-1',
            ...$daten,
        ]);
    }

    /** Kunde KEF mit Kontakt, Kundenzugang und einem aktiven, freigegebenen Projekt. */
    private function kef(): array
    {
        $kunde = Customer::factory()->create(['name' => 'Kein Einzelfall', 'kuerzel' => 'KEF']);
        $kunde->kontakte()->create(['name' => 'Karla Kef', 'email' => 'Karla@KEF.example']);
        $projekt = Project::factory()->for($kunde, 'customer')->create(['name' => 'Website', 'slug' => 'kef-website', 'status' => ProjektStatus::Aktiv, 'kunden_sichtbar' => true]);
        $zugang = User::factory()->create([
            'rolle' => Rolle::Kunde, 'panel_zugang' => true, 'aktiv' => true, 'customer_id' => $kunde->id,
            'email' => 'zugang@kef.example', 'mail_benachrichtigungen' => true,
            'benachrichtigungs_email' => 'kunde@example.org', 'benachrichtigungs_email_bestaetigt_at' => now(),
        ]);

        return [$kunde, $projekt, $zugang];
    }

    private function assertKundeHatNichtsErfahren(User $zugang): void
    {
        defer()->invoke();

        $this->assertSame(0, $zugang->notifications()->count());
        $this->assertSame(0, Postausgang::where('user_id', $zugang->id)->count());
        Mail::assertNotSent(Glockenmeldung::class, fn ($mail) => $mail->hasTo('kunde@example.org'));
    }

    public function test_nur_mit_dem_n8n_token(): void
    {
        $this->mail(token: 'falsch')->assertStatus(401);
        $this->mail(token: 'website-token')->assertStatus(401);
        $this->assertSame(0, Ticket::count());
    }

    public function test_mail_eines_bekannten_kontakts_wird_ticket_im_richtigen_projekt(): void
    {
        [$kunde, $projekt, $zugang] = $this->kef();

        $antwort = $this->mail()->assertCreated()->json();

        $this->assertSame('neu', $antwort['ergebnis']);
        $this->assertTrue($antwort['neu']);
        $this->assertTrue($antwort['kunde_erkannt']);
        $this->assertSame('Kein Einzelfall', $antwort['ticket']['kunde']);
        $this->assertSame('Website', $antwort['ticket']['projekt']);
        $this->assertStringStartsWith('KEF-', $antwort['ticket']['kennung']);

        $ticket = Ticket::sole();
        $this->assertSame('Formular geht nicht', $ticket->titel);
        $this->assertSame(Quelle::Email, $ticket->quelle);
        $this->assertSame('msg-1', $ticket->external_ref);
        $this->assertSame('thr-1', $ticket->mail_thread_id);
        $this->assertSame('2026-12-12', $ticket->faellig_am->toDateString());
        $this->assertSame('hoch', $ticket->prioritaet->value);
        $this->assertNull($ticket->seite);
        $this->assertStringContainsString('Zusammenfassung: Kontaktformular sendet nicht.', $ticket->beschreibung);
        $this->assertStringContainsString('Hallo, das Formular schickt nichts ab.', $ticket->beschreibung);

        // Intern, obwohl das Projekt freigegeben ist.
        $this->assertFalse($ticket->sichtbarFuerKunden());
        $this->assertFalse($zugang->can('view', $ticket));

        // Nils bekommt die Glocke, der Kunde nichts.
        $this->assertSame(1, $this->nils->notifications()->count());
        $this->assertKundeHatNichtsErfahren($zugang);
    }

    public function test_folgemail_im_selben_verlauf_wird_angehaengt(): void
    {
        [, , $zugang] = $this->kef();
        $this->mail()->assertCreated();

        $antwort = $this->mail(['message_id' => 'msg-2', 'text' => 'Noch ein Screenshot anbei.'])->assertOk()->json();

        $this->assertSame('angehaengt', $antwort['ergebnis']);
        $this->assertFalse($antwort['neu']);
        $this->assertSame(1, Ticket::count());

        $eintrag = Comment::sole();
        $this->assertTrue($eintrag->istMail());
        $this->assertTrue($eintrag->ist_intern);
        $this->assertNull($eintrag->user_id);
        $this->assertSame('Karla Kef <karla@kef.example>', $eintrag->autorAnzeige());
        $this->assertStringContainsString('Noch ein Screenshot anbei.', $eintrag->body);
        $this->assertSame('2026-12-09 07:15', $eintrag->created_at->utc()->format('Y-m-d H:i'));

        // Eine Glocke fürs Ticket, eine für die Folgemail — nicht mehr.
        $this->assertSame(2, $this->nils->notifications()->count());
        $this->assertKundeHatNichtsErfahren($zugang);
    }

    public function test_doppelte_message_id_legt_nichts_an(): void
    {
        $this->kef();
        $erste = $this->mail()->assertCreated()->json();

        $zweite = $this->mail()->assertOk()->json();
        $this->assertSame('doppelt', $zweite['ergebnis']);
        $this->assertFalse($zweite['neu']);
        $this->assertSame($erste['ticket']['kennung'], $zweite['ticket']['kennung']);

        $this->mail(['message_id' => 'msg-2'])->assertOk();
        $this->assertSame('doppelt', $this->mail(['message_id' => 'msg-2'])->json('ergebnis'));

        $this->assertSame(1, Ticket::count());
        $this->assertSame(1, Comment::count());
    }

    public function test_erledigtes_ticket_geht_wieder_auf_archiviertes_bekommt_ein_neues(): void
    {
        [, , $zugang] = $this->kef();
        $this->mail()->assertCreated();
        $ticket = Ticket::sole();
        $ticket->update(['ticket_status_id' => TicketStatus::where('slug', 'erledigt')->value('id')]);

        $antwort = $this->mail(['message_id' => 'msg-2'])->json();
        $this->assertTrue($antwort['wieder_geoeffnet']);
        $this->assertSame('Offen', $ticket->fresh()->status->name);
        $this->assertTrue($this->nils->notifications()->get()->contains(fn ($n) => str_contains($n->data['title'], 'wieder geöffnet')));

        $ticket->archivieren($this->nils, 'Erledigt und abgelegt');
        $antwort = $this->mail(['message_id' => 'msg-3'])->assertCreated()->json();
        $this->assertSame('neu', $antwort['ergebnis']);
        $this->assertSame($ticket->kennung(), $antwort['verweis_auf']);
        $neu = Ticket::sole();
        $this->assertStringContainsString('Folgemail zu '.$ticket->kennung(), $neu->beschreibung);

        // Die nächste Folgemail landet am neuen Ticket.
        $this->assertSame('angehaengt', $this->mail(['message_id' => 'msg-4'])->json('ergebnis'));
        $this->assertSame(1, $neu->comments()->count());

        $this->assertKundeHatNichtsErfahren($zugang);
    }

    public function test_unbekannter_absender_und_leads_landen_im_eingang(): void
    {
        [$kunde, , $zugang] = $this->kef();

        $antwort = $this->mail(['von_email' => 'fremd@irgendwo.example', 'von_name' => 'Fremd'])->assertCreated()->json();
        $this->assertFalse($antwort['kunde_erkannt']);
        $this->assertSame('Anfragen', $antwort['ticket']['projekt']);

        // Bekannter Kontakt, aber als Lead einsortiert: Eingang, mit Verweis auf den Kunden.
        $antwort = $this->mail(['message_id' => 'msg-2', 'thread_id' => 'thr-2', 'kategorie' => 'lead'])->assertCreated()->json();
        $this->assertSame('Anfragen', $antwort['ticket']['projekt']);
        $this->assertSame($kunde->id, Ticket::where('mail_thread_id', 'thr-2')->value('interessent_id'));

        $this->assertKundeHatNichtsErfahren($zugang);
    }

    public function test_domain_zaehlt_nur_ohne_freemailer_und_nur_eindeutig(): void
    {
        [$kunde] = $this->kef();
        $kunde->update(['website' => 'https://www.kef.example/']);
        $gmailKunde = Customer::factory()->create(['kuerzel' => 'GMX', 'email' => 'firma@gmail.com']);

        // Andere Person derselben Firma: über die Domain erkannt.
        $antwort = $this->mail(['von_email' => 'neu@kef.example', 'von_name' => 'Neu'])->json();
        $this->assertTrue($antwort['kunde_erkannt']);
        $this->assertSame('Kein Einzelfall', $antwort['ticket']['kunde']);

        // Freemailer: nie als Firma, auch wenn ein Kunde dort eine Adresse hat.
        $antwort = $this->mail(['message_id' => 'm2', 'thread_id' => 't2', 'von_email' => 'jemand@gmail.com'])->json();
        $this->assertFalse($antwort['kunde_erkannt']);
        $this->assertSame('Anfragen', $antwort['ticket']['projekt']);

        // Die genaue Adresse beim Freemailer zählt aber.
        $antwort = $this->mail(['message_id' => 'm3', 'thread_id' => 't3', 'von_email' => 'Firma@gmail.com'])->json();
        $this->assertTrue($antwort['kunde_erkannt']);
        // Er hat kein Projekt: Eingang, mit Verweis.
        $this->assertSame($gmailKunde->name, $antwort['erkannter_kunde']);
        $this->assertSame('Anfragen', $antwort['ticket']['projekt']);

        // Zwei Kunden mit derselben Domain: nicht raten.
        Customer::factory()->create(['kuerzel' => 'ZWO', 'email' => 'info@kef.example']);
        $antwort = $this->mail(['message_id' => 'm4', 'thread_id' => 't4', 'von_email' => 'wieder-neu@kef.example'])->json();
        $this->assertFalse($antwort['kunde_erkannt']);
    }

    public function test_mehrere_projekte_support_oder_zuletzt_aktiv_und_lerndex(): void
    {
        [$kunde, $website] = $this->kef();
        $support = Project::factory()->for($kunde, 'customer')->create(['name' => 'Support', 'slug' => 'kef-support', 'status' => ProjektStatus::Aktiv]);

        $this->assertSame('Support', $this->mail()->json('ticket.projekt'));

        $support->update(['slug' => 'kef-relaunch', 'name' => 'Relaunch']);
        Ticket::factory()->for($website)->create(['updated_at' => now()->addMinute()]);
        $this->assertSame('Website', $this->mail(['message_id' => 'm2', 'thread_id' => 't2'])->json('ticket.projekt'));

        // Lerndex: Kunde LDX, Fehler als Art; ein Projekt lässt sich vorgeben.
        $ldx = Customer::factory()->create(['name' => 'Lerndex', 'kuerzel' => 'LDX']);
        Project::factory()->for($ldx, 'customer')->create(['name' => 'Lerndex App', 'slug' => 'lerndex-app', 'status' => ProjektStatus::Aktiv]);
        $antwort = $this->mail(['message_id' => 'm3', 'thread_id' => 't3', 'von_email' => 'schueler@gmail.com', 'kategorie' => 'lerndex', 'unterart' => 'fehler'])->json();
        $this->assertSame('Lerndex App', $antwort['ticket']['projekt']);
        $this->assertSame(TicketArt::Fehler, Ticket::where('mail_thread_id', 't3')->first()->art);

        $this->assertSame('Website', $this->mail(['message_id' => 'm4', 'thread_id' => 't4', 'projekt' => 'kef-website', 'von_email' => 'x@gmail.com'])->json('ticket.projekt'));
    }

    public function test_erledigen_eines_mail_tickets_meldet_dem_kunden_nichts(): void
    {
        [, , $zugang] = $this->kef();
        $this->mail()->assertCreated();
        $ticket = Ticket::sole();

        $this->actingAs($this->nils);
        $ticket->update(['ticket_status_id' => TicketStatus::where('slug', 'erledigt')->value('id')]);

        $this->assertKundeHatNichtsErfahren($zugang);
    }
}
