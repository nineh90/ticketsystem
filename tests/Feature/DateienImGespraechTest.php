<?php

namespace Tests\Feature;

use App\Enums\Quelle;
use App\Enums\Rolle;
use App\Filament\Kunde\Resources\Anliegen\Pages\ViewAnliegen;
use App\Filament\Kunde\Resources\Anliegen\RelationManagers\AntwortenRelationManager;
use App\Filament\Kunde\Resources\Anliegen\RelationManagers\DateienRelationManager;
use App\Filament\Resources\Tickets\Pages\ViewTicket;
use App\Filament\Resources\Tickets\RelationManagers\AnhaengeRelationManager;
use App\Livewire\Ticketverlauf;
use App\Models\Attachment;
use App\Models\Comment;
use App\Models\Customer;
use App\Models\Project;
use App\Models\Ticket;
use App\Models\TicketStatus;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\TestCase;

/**
 * Bilder und PDFs im Gespräch am Ticket (NID-39).
 *
 * Der Schwerpunkt liegt wie bei den Notizen darauf, was nicht nach außen
 * dringt: die Datei einer internen Notiz hängt in derselben Tabelle wie die
 * Anhänge, die der Kunde sieht. Wenn diese Tests fallen, liest er mit.
 */
class DateienImGespraechTest extends TestCase
{
    use RefreshDatabase;

    private User $nils;

    private User $kundenzugang;

    private Ticket $ticket;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake(Attachment::PLATTE);

        $kunde = Customer::factory()->create();
        $projekt = Project::factory()->for($kunde, 'customer')->create(['kunden_sichtbar' => true]);

        $this->nils = User::factory()->create(['rolle' => Rolle::Admin, 'panel_zugang' => true]);
        $this->kundenzugang = User::factory()->create([
            'rolle' => Rolle::Kunde,
            'panel_zugang' => true,
            'customer_id' => $kunde->id,
        ]);

        $this->ticket = Ticket::factory()->for($projekt, 'project')->create([
            'ticket_status_id' => TicketStatus::factory()->create()->id,
            'quelle' => Quelle::Kunde,
        ]);
    }

    private function beitrag(string $text, bool $intern, array $dateien): Comment
    {
        Livewire::actingAs($this->nils)
            ->test(Ticketverlauf::class, ['ticket' => $this->ticket])
            ->set('entwurf', $text)
            ->set('intern', $intern)
            ->set('neueAnlagen', $dateien)
            ->assertHasNoErrors()
            ->call('senden')
            ->assertHasNoErrors();

        return Comment::query()->latest('id')->first();
    }

    private function alsKunde(): void
    {
        $this->actingAs($this->kundenzugang, 'kunde');
        Filament::setCurrentPanel('kunde');
    }

    public function test_bild_und_pdf_gehen_mit_dem_beitrag_und_landen_in_der_ablage(): void
    {
        $kommentar = $this->beitrag('Schau mal', true, [
            UploadedFile::fake()->image('fehler.png'),
            UploadedFile::fake()->createWithContent('angebot.pdf', "%PDF-1.4\n%%EOF\n"),
        ]);

        $this->assertSame(['fehler.png', 'angebot.pdf'], $kommentar->anhaenge->pluck('dateiname')->all());
        $this->assertSame(['image/png', 'application/pdf'], $kommentar->anhaenge->pluck('mime')->all());

        foreach ($kommentar->anhaenge as $anhang) {
            $this->assertSame($this->ticket->id, $anhang->ticket_id);
            $this->assertSame($this->nils->id, $anhang->user_id);
            $this->assertStringStartsWith('anhaenge/'.$this->ticket->id.'/', $anhang->pfad);
            Storage::disk(Attachment::PLATTE)->assertExists($anhang->pfad);
        }
    }

    public function test_zweimal_waehlen_behaelt_beide_und_entfernen_nimmt_eine_heraus(): void
    {
        $verlauf = Livewire::actingAs($this->nils)
            ->test(Ticketverlauf::class, ['ticket' => $this->ticket])
            ->set('neueAnlagen', [UploadedFile::fake()->image('eins.png')])
            ->set('neueAnlagen', [UploadedFile::fake()->image('zwei.png')])
            ->assertCount('anlagen', 2)
            ->assertSee('eins.png')
            ->assertSee('zwei.png');

        $verlauf->call('anlageEntfernen', 0)
            ->assertCount('anlagen', 1)
            ->assertDontSee('eins.png')
            ->call('senden');

        $this->assertSame(['zwei.png'], Attachment::query()->pluck('dateiname')->all());
    }

    public function test_ein_beitrag_darf_nur_aus_einer_datei_bestehen(): void
    {
        $kommentar = $this->beitrag('', false, [UploadedFile::fake()->image('nur-das.png')]);

        $this->assertSame('', $kommentar->body);
        $this->assertSame(1, $kommentar->anhaenge()->count());

        // Ohne Text und ohne Datei bleibt es beim Nichts.
        Livewire::actingAs($this->nils)->test(Ticketverlauf::class, ['ticket' => $this->ticket])->call('senden');

        $this->assertSame(1, Comment::query()->count());
    }

    public function test_die_meldung_zu_einem_beitrag_ohne_text_ist_nicht_leer(): void
    {
        $this->beitrag('', false, [UploadedFile::fake()->image('nur-das.png')]);

        $this->assertSame('Datei angehängt', $this->kundenzugang->notifications()->first()->data['body']);
    }

    public function test_verbotene_dateien_werden_abgewiesen(): void
    {
        Livewire::actingAs($this->nils)
            ->test(Ticketverlauf::class, ['ticket' => $this->ticket])
            ->set('neueAnlagen', [UploadedFile::fake()->createWithContent('boese.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>')])
            ->assertHasErrors('neueAnlagen.0')
            ->assertSee('Erlaubt sind Bilder')
            ->assertCount('anlagen', 0);

        Livewire::actingAs($this->nils)
            ->test(Ticketverlauf::class, ['ticket' => $this->ticket])
            ->set('neueAnlagen', [UploadedFile::fake()->image('riesig.png')->size(16 * 1024 + 1)])
            ->assertHasErrors('neueAnlagen.0');
    }

    public function test_die_datei_einer_internen_notiz_bleibt_beim_team(): void
    {
        // Der wichtigste Test hier.
        $anhang = $this->beitrag('Unter uns', true, [UploadedFile::fake()->image('intern.png')])->anhaenge->first();

        $this->assertTrue($this->nils->can('view', $anhang));
        $this->assertFalse($this->kundenzugang->can('view', $anhang));

        $this->alsKunde();

        $this->get(route('kunde.anhang.zeigen', $anhang))->assertForbidden();

        Livewire::test(DateienRelationManager::class, ['ownerRecord' => $this->ticket, 'pageClass' => ViewAnliegen::class])
            ->assertCanNotSeeTableRecords([$anhang]);

        Livewire::test(ViewAnliegen::class, ['record' => $this->ticket->getKey()])
            ->assertDontSee('intern.png')
            ->assertDontSee($anhang->url());
    }

    public function test_die_datei_einer_sichtbaren_antwort_sieht_der_kunde(): void
    {
        $anhang = $this->beitrag('Für Sie', false, [UploadedFile::fake()->image('fuer-sie.png')])->anhaenge->first();

        $this->alsKunde();

        $this->get(route('kunde.anhang.zeigen', $anhang))->assertOk();

        Livewire::test(DateienRelationManager::class, ['ownerRecord' => $this->ticket, 'pageClass' => ViewAnliegen::class])
            ->assertCanSeeTableRecords([$anhang]);

        Livewire::test(AntwortenRelationManager::class, ['ownerRecord' => $this->ticket, 'pageClass' => ViewAnliegen::class])
            ->assertSee('Für Sie')
            ->assertSeeHtml('fuer-sie.png');
    }

    public function test_die_vorschau_oben_zeigt_nur_anhaenge_am_ticket(): void
    {
        $kommentar = $this->beitrag('Mit Bild', false, [UploadedFile::fake()->image('im-gespraech.png')]);

        $this->assertSame(1, $kommentar->anhaenge()->count());
        $this->assertSame(0, $this->ticket->bilder()->count());
    }

    public function test_der_kunde_antwortet_mit_datei(): void
    {
        $this->alsKunde();

        Livewire::test(AntwortenRelationManager::class, ['ownerRecord' => $this->ticket, 'pageClass' => ViewAnliegen::class])
            ->callAction(TestAction::make('create')->table(), data: [
                'body' => 'Hier der Fehler',
                'dateien' => [UploadedFile::fake()->image('vom-kunden.png')],
            ])
            ->assertHasNoActionErrors();

        $kommentar = $this->ticket->comments()->first();
        $anhang = $kommentar->anhaenge->first();

        $this->assertSame('Hier der Fehler', $kommentar->body);
        $this->assertFalse($kommentar->ist_intern);
        $this->assertSame('vom-kunden.png', $anhang->dateiname);
        $this->assertSame($this->kundenzugang->id, $anhang->user_id);
        Storage::disk(Attachment::PLATTE)->assertExists($anhang->pfad);
    }

    public function test_der_kunde_kann_nur_eine_datei_schicken_aber_nicht_nichts(): void
    {
        $this->alsKunde();

        $antworten = fn () => Livewire::test(AntwortenRelationManager::class, ['ownerRecord' => $this->ticket, 'pageClass' => ViewAnliegen::class]);

        $antworten()->callAction(TestAction::make('create')->table(), data: ['body' => ''])
            ->assertHasActionErrors(['body']);

        $this->assertSame(0, $this->ticket->comments()->count());

        $antworten()->callAction(TestAction::make('create')->table(), data: [
            'body' => '',
            'dateien' => [UploadedFile::fake()->image('nur-das.png')],
        ])->assertHasNoActionErrors();

        $this->assertSame('', $this->ticket->comments()->first()->body);
    }

    public function test_seine_datei_im_verlauf_kann_der_kunde_nicht_loeschen(): void
    {
        $kommentar = Comment::factory()->create([
            'ticket_id' => $this->ticket->id,
            'user_id' => $this->kundenzugang->id,
            'ist_intern' => false,
        ]);

        $ausDemVerlauf = $this->ticket->attachments()->create([
            'user_id' => $this->kundenzugang->id, 'comment_id' => $kommentar->id,
            'pfad' => 'anhaenge/x/a__a.png', 'dateiname' => 'a.png', 'mime' => 'image/png',
        ]);
        $amTicket = $this->ticket->attachments()->create([
            'user_id' => $this->kundenzugang->id,
            'pfad' => 'anhaenge/x/b__b.png', 'dateiname' => 'b.png', 'mime' => 'image/png',
        ]);

        $this->assertFalse($this->kundenzugang->can('delete', $ausDemVerlauf));
        $this->assertTrue($this->kundenzugang->can('delete', $amTicket));
    }

    public function test_ein_geloeschter_kommentar_nimmt_seine_dateien_mit(): void
    {
        $kommentar = $this->beitrag('Weg damit', true, [UploadedFile::fake()->image('weg.png')]);
        $pfad = $kommentar->anhaenge->first()->pfad;

        Livewire::actingAs($this->nils)
            ->test(Ticketverlauf::class, ['ticket' => $this->ticket])
            ->call('loeschen', $kommentar->id);

        $this->assertSame(0, Attachment::query()->count());
        Storage::disk(Attachment::PLATTE)->assertMissing($pfad);
    }

    public function test_der_reiter_anhaenge_sagt_woher_eine_datei_kommt(): void
    {
        $this->beitrag('Unter uns', true, [UploadedFile::fake()->image('intern.png')]);

        Livewire::actingAs($this->nils)
            ->test(AnhaengeRelationManager::class, ['ownerRecord' => $this->ticket, 'pageClass' => ViewTicket::class])
            ->assertSee('intern.png')
            ->assertSee('Interne Notiz');
    }
}
