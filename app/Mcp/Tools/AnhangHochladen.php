<?php

namespace App\Mcp\Tools;

use App\Mcp\Aufloesen;
use App\Mcp\Darstellung;
use App\Mcp\Werkzeug;
use App\Models\Attachment;
use App\Models\Comment;
use App\Support\Dateigroesse;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * Eine Datei an ein Ticket hängen: aus einer Adresse oder als base64.
 *
 * **Nie für den Kunden sichtbar.** Ein Anhang direkt am Ticket stünde im
 * Kundenbereich. Deshalb hängt die Datei an einer internen Notiz, die dabei
 * entsteht. Die Datei einer internen Notiz ist eine interne Notiz
 * (Attachment::scopeFuerKunden, NID-39); im Deck steht sie unter "Anhänge"
 * mit "Interne Notiz".
 *
 * Nur Bilder (PNG, JPG, GIF, WebP) und PDF bis 10 MB. Der Typ wird aus dem
 * Inhalt bestimmt, nicht aus dem Namen.
 *
 * Beim Laden über eine Adresse holt der Server die Datei selbst. Damit
 * daraus kein Weg ins interne Netz wird: nur https, keine Weiterleitungen,
 * und die Adresse muss auf eine öffentliche IP zeigen. Die geprüfte IP wird
 * für den Abruf festgehalten, damit der Name zwischen Prüfung und Abruf
 * nicht umgebogen werden kann.
 */
#[Name('anhang_hochladen')]
#[Title('Anhang hochladen')]
#[Description('Bild (PNG, JPG, GIF, WebP) oder PDF bis 10 MB an ein Ticket hängen, aus einer https-Adresse oder als base64. Immer intern, der Kunde sieht es nie.')]
class AnhangHochladen extends Werkzeug
{
    /** Erlaubte Typen und die Endung, die der Dateiname bekommt. */
    public const TYPEN = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'application/pdf' => 'pdf',
    ];

    /** Vorgabe 10 MB (config ticketsystem.sunny_anhang_max_bytes). */
    public static function maxBytes(): int
    {
        return (int) config('ticketsystem.sunny_anhang_max_bytes', 10 * 1024 * 1024);
    }

    public function handle(Request $request): Response
    {
        $daten = $this->pruefen($request, [
            'ticket' => ['required', 'string', 'max:300'],
            'dateiname' => ['required', 'string', 'min:1', 'max:120'],
            'url' => ['required_without:inhalt_base64', 'prohibits:inhalt_base64', 'nullable', 'url:https', 'max:2048'],
            // base64 von 10 MB sind knapp 14 Millionen Zeichen.
            'inhalt_base64' => ['required_without:url', 'nullable', 'string', 'max:'.(int) ceil(self::maxBytes() * 4 / 3 + 100)],
            'notiz' => ['sometimes', 'nullable', 'string', 'max:2000'],
        ]);

        $nutzer = $this->nutzer();
        $ticket = Aufloesen::ticket($daten['ticket'], $nutzer);

        if ($ticket === null) {
            return $this->fehler("Ticket „{$daten['ticket']}“ nicht gefunden.");
        }

        if ($nutzer->cannot('update', $ticket)) {
            return $this->fehler('Keine Berechtigung, an dieses Ticket etwas anzuhängen.');
        }

        $inhalt = filled($daten['url'] ?? null)
            ? $this->laden($daten['url'])
            : $this->entpacken((string) $daten['inhalt_base64']);

        if ($inhalt instanceof Response) {
            return $inhalt;
        }

        if (strlen($inhalt) === 0) {
            return $this->fehler('Die Datei ist leer.');
        }

        if (strlen($inhalt) > self::maxBytes()) {
            return $this->fehler('Die Datei ist zu groß ('.Dateigroesse::lesbar(strlen($inhalt)).'). Höchstens '.Dateigroesse::lesbar(self::maxBytes()).'.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($inhalt) ?: '';

        if (! array_key_exists($mime, self::TYPEN)) {
            return $this->fehler('Dieser Dateityp geht nicht ('.($mime ?: 'unbekannt').'). Erlaubt sind PNG, JPG, GIF, WebP und PDF.');
        }

        $name = $this->sichererName($daten['dateiname'], self::TYPEN[$mime]);
        $pfad = 'anhaenge/'.$ticket->getKey().'/'.Str::random(24).'__'.$name;
        $platte = Storage::disk(Attachment::PLATTE);

        if (! $platte->put($pfad, $inhalt)) {
            return $this->fehler('Die Datei konnte nicht gespeichert werden.');
        }

        try {
            [$kommentar, $anhang] = DB::transaction(function () use ($ticket, $nutzer, $daten, $name, $pfad, $mime, $inhalt) {
                $notiz = trim((string) ($daten['notiz'] ?? ''));

                $kommentar = Comment::create([
                    'ticket_id' => $ticket->getKey(),
                    'user_id' => $nutzer->getKey(),
                    'body' => 'Anhang: '.$name.($notiz !== '' ? "\n\n".$notiz : ''),
                    'ist_intern' => true,
                ]);

                $anhang = $ticket->attachments()->create([
                    'user_id' => $nutzer->getKey(),
                    'comment_id' => $kommentar->getKey(),
                    'pfad' => $pfad,
                    'dateiname' => $name,
                    'mime' => $mime,
                    'groesse' => strlen($inhalt),
                ]);

                return [$kommentar, $anhang];
            });
        } catch (\Throwable $e) {
            $platte->delete($pfad);

            throw $e;
        }

        return $this->antwort([
            'hochgeladen' => true,
            'anhang' => [
                'dateiname' => $anhang->dateiname,
                'typ' => $anhang->mime,
                'groesse' => $anhang->groesseLesbar(),
                'kunde_sieht_es' => false,
                'url' => route('anhang.zeigen', $anhang),
            ],
            'notiz_id' => $kommentar->getKey(),
            'ticket' => Darstellung::ticket($ticket->fresh()),
        ]);
    }

    /** @return string|Response Inhalt oder Fehler */
    private function entpacken(string $base64): string|Response
    {
        // Auch "data:image/png;base64,..." annehmen; nur der Teil nach dem Komma zählt.
        if (str_starts_with($base64, 'data:') && str_contains($base64, ',')) {
            $base64 = Str::after($base64, ',');
        }

        $inhalt = base64_decode(preg_replace('/\s+/', '', $base64) ?? '', true);

        return $inhalt === false ? $this->fehler('inhalt_base64 ist kein gültiges base64.') : $inhalt;
    }

    /** @return string|Response Inhalt oder Fehler */
    private function laden(string $url): string|Response
    {
        $teile = parse_url($url);
        $host = $teile['host'] ?? '';
        $port = (int) ($teile['port'] ?? 443);

        if (($teile['scheme'] ?? '') !== 'https' || $host === '' || isset($teile['user']) || $port !== 443) {
            return $this->fehler('Nur https-Adressen ohne Zugangsdaten und ohne eigenen Port.');
        }

        $ip = $this->oeffentlicheIp(trim($host, '[]'));

        if ($ip === null) {
            return $this->fehler('Die Adresse zeigt nicht auf einen öffentlichen Server. Interne Adressen sind gesperrt.');
        }

        $geladen = 0;

        try {
            $antwort = Http::timeout(20)
                ->connectTimeout(5)
                ->withOptions([
                    'allow_redirects' => false,
                    'curl' => [CURLOPT_RESOLVE => [$host.':443:'.$ip]],
                    // Abbrechen, sobald mehr kommt als erlaubt, statt erst
                    // alles in den Speicher zu laden.
                    'progress' => function ($gesamt, $bisher) use (&$geladen) {
                        $geladen = $bisher;

                        if ($gesamt > self::maxBytes() || $bisher > self::maxBytes()) {
                            throw new \OverflowException('zu groß');
                        }
                    },
                ])
                ->get($url);
        } catch (\Throwable $e) {
            if ($e instanceof \OverflowException || $e->getPrevious() instanceof \OverflowException || $geladen > self::maxBytes()) {
                return $this->fehler('Die Datei ist zu groß. Höchstens '.Dateigroesse::lesbar(self::maxBytes()).'.');
            }

            return $this->fehler('Die Adresse ließ sich nicht laden.');
        }

        if ($antwort->redirect()) {
            return $this->fehler('Die Adresse leitet weiter. Bitte die endgültige Adresse der Datei angeben.');
        }

        if (! $antwort->successful()) {
            return $this->fehler('Die Adresse antwortet mit '.$antwort->status().'.');
        }

        return $antwort->body();
    }

    /** Die erste öffentliche IP des Namens, oder null. */
    private function oeffentlicheIp(string $host): ?string
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            $ips = array_merge(
                array_column(@dns_get_record($host, DNS_A) ?: [], 'ip'),
                array_column(@dns_get_record($host, DNS_AAAA) ?: [], 'ipv6'),
            );
        }

        if ($ips === []) {
            return null;
        }

        // Zeigt auch nur eine Adresse ins interne Netz, gilt der Name nicht.
        foreach ($ips as $ip) {
            if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
                return null;
            }
        }

        return $ips[0];
    }

    /** Nur harmlose Zeichen, und die Endung passt zum Inhalt. */
    private function sichererName(string $name, string $endung): string
    {
        $basis = Str::of(pathinfo($name, PATHINFO_FILENAME))
            ->replaceMatches('/[^\p{L}\p{N}._-]+/u', '-')
            ->trim('-.')
            ->limit(80, '')
            ->toString();

        return ($basis !== '' ? $basis : 'anhang').'.'.$endung;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'ticket' => $schema->string()->max(300)->required()->description('Kennung wie LDX-5 oder die Adresse im Deck.'),
            'dateiname' => $schema->string()->max(120)->required()->description('Name der Datei, z. B. "screenshot-startseite.png". Die Endung richtet sich nach dem Inhalt.'),
            'url' => $schema->string()->max(2048)->description('https-Adresse der Datei (ohne Weiterleitung). Statt inhalt_base64.'),
            'inhalt_base64' => $schema->string()->description('Die Datei als base64 (auch data:-URL). Statt url.'),
            'notiz' => $schema->string()->max(2000)->description('Optional: wozu die Datei gehört. Steht in der internen Notiz.'),
        ];
    }
}
