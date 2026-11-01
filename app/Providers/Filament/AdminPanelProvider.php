<?php

namespace App\Providers\Filament;

use App\Filament\Auth\Anmeldung;
use App\Filament\AvatarProviders\InitialenAvatar;
use App\Filament\Pages\Betrieb;
use App\Filament\Pages\MeinBereich;
use App\Filament\Pages\Profil;
use App\Filament\Resources\Tickets\TicketResource;
use App\Http\Middleware\PasswortWechseln;
use App\Http\Middleware\SicherheitsHeader;
use Filament\Actions\Action;
use Filament\Enums\ThemeMode;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Illuminate\Contracts\View\View;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            // Panel liegt auf der Wurzel: intern.nils-digital.de führt direkt
            // ins Dashboard bzw. auf /login. Ein späterer Kundenbereich wird
            // ein zweites Panel mit ->id('kunde')->path('kunde').
            ->path('')
            ->viteTheme('resources/css/filament/admin/theme.css')
            // Eigene Anmeldeseite: sie erkennt einen Kundenzugang und schickt
            // ihn weiter, statt ihn wie ein falsches Passwort abzuweisen.
            ->login(Anmeldung::class)
            // Eigene Profilseite: jeder ändert Name und Passwort selbst.
            // Ohne sie müsste ein Admin jedes Passwort vergeben — es ginge
            // also durch fremde Hände und wäre nie nur dem Nutzer bekannt.
            //
            // Seit dem 19.08. eine eigene Klasse statt Filaments Vorlage:
            // dort wählt jeder auch seine Mail-Themen selbst. Vorher stand
            // das ausschließlich unter Maschinenraum → Crew, also an der
            // Stelle, an der einer für einen anderen entscheidet.
            ->profile(Profil::class, isSimple: false)
            // "Passwort vergessen" — seit dem 01.09.2026 an.
            //
            // Es stand aus einem guten Grund aus: mit MAIL_MAILER=log wäre
            // der Knopf ein Versprechen gewesen, das nichts einlöst — die
            // Mail landet im Protokoll, der Nutzer wartet. Seit dem 19.08.
            // läuft der Strato-SMTP, damit ist die Bedingung erfüllt, unter
            // der hier von Anfang an "einkommentieren" stand.
            //
            // Beide Panels teilen sich den Broker "users": derselbe Provider,
            // dasselbe Model, dieselbe Tabelle (config/auth.php). Ein zweiter
            // wäre eine Datei mehr, die bei jeder Änderung mitgepflegt werden
            // müsste, ohne etwas zu trennen — die Trennung der Bereiche
            // besorgt canAccessPanel und nicht der Broker.
            ->passwordReset()

            // "ND-Deck" statt "Nils-Digital": das hier ist das Werkzeug, und
            // wer damit arbeitet, weiß, in wessen Betrieb er sitzt. Der Name
            // steht damit auch im Browser-Titel jeder Seite.
            // Der Kundenbereich bleibt bei "Nils-Digital" — siehe
            // KundePanelProvider.
            ->brandName('ND-Deck')
            // Die Glocke. Sie kam mit dem Kundenbereich: bis dahin entstand
            // jede Änderung durch jemanden, der ohnehin gerade davorsaß.
            // Ein Kundenanliegen entsteht dagegen, während niemand hinschaut,
            // und darf nicht erst beim nächsten Blick in die Liste auffallen.
            ->databaseNotifications()
            // Takt aus config/benachrichtigungen.php — beide Panels teilen
            // ihn, damit sie nicht auseinanderlaufen.
            ->databaseNotificationsPolling(config('benachrichtigungen.glocke_takt'))
            // Logo UND Schriftzug: Filament zeigt sonst nur eines von beiden.
            ->brandLogo(fn () => view('filament.marke-intern'))
            // Bewusst ein wurzelrelativer Pfad statt asset(): Provider
            // laufen VOR der Middleware, trustProxies hat dort also noch
            // nicht gegriffen, und asset() baute die Adresse mit http://
            // zusammen. Ergebnis war gemischter Inhalt — der Browser meldete
            // die Seite als nicht sicher, obwohl das Zertifikat einwandfrei
            // ist. Ein relativer Pfad übernimmt schlicht das Schema der Seite.
            ->favicon('/favicon-32x32.png')
            // Markenfarbe der Website (css/main.css: --accent: #00bcd4).
            ->colors([
                'primary' => Color::hex('#00bcd4'),
            ])
            // Die Website ist dark-only, das Ticketsystem bleibt es auch.
            ->defaultThemeMode(ThemeMode::Dark)
            // Statt Filaments Voreinstellung, die für jeden Namen ein Bild von
            // ui-avatars.com holt und dabei die Klarnamen der Mitarbeiter nach
            // außen gibt.
            ->defaultAvatarProvider(InitialenAvatar::class)
            // Der Weg in den Kundenbereich, im Benutzermenü oben rechts.
            // Ohne ihn ist /kunde eine Adresse, die man kennen muss — und
            // genau daran ist die erste Anmeldung eines Kundenzugangs
            // gescheitert. Dank getrennter Guards führt der Klick nicht aus
            // der eigenen Sitzung heraus: man landet auf der Kundenanmeldung
            // und bleibt intern angemeldet.
            ->userMenuItems([
                Action::make('kundenbereich')
                    ->label('Kundenbereich ansehen')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn () => route('filament.kunde.auth.login'))
                    ->openUrlInNewTab()
                    ->visible(fn () => auth()->user()?->istAdmin() ?? false),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            // Zwei Einstiegsseiten statt eines Dashboards. Filaments
            // Dashboard::class ist damit raus — MeinBereich tritt an seine
            // Stelle und liegt auf derselben Adresse (routePath '/').
            //
            // Welche Karte auf welcher Seite steht, sagen die Seiten selbst
            // (getWidgets()) und nicht mehr eine gemeinsame Liste hier. Das
            // ist der Punkt der Trennung: die Zuordnung steht da, wo man sie
            // sucht, wenn man eine der beiden Seiten vor sich hat.
            ->pages([
                MeinBereich::class,
                Betrieb::class,
            ])
            // Die Widgets müssen trotzdem entdeckt werden — Filament meldet
            // sie dabei als Livewire-Komponenten an, und ohne das lässt sich
            // keine davon darstellen, gleich von welcher Seite aus.
            //
            // AccountWidget und FilamentInfoWidget sind bewusst nicht dabei:
            // das eine wiederholt nur den Namen aus der Kopfleiste, das
            // andere wirbt für Filament. Beide kosten die beste Stelle.
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // Der Hinweis "das hier ist nicht live" — Rahmen und Schild, nur
            // in der lokalen Umgebung. Begründung in der Ansicht.
            //
            // BODY_START und nicht PAGE_START: der Haken sitzt im Grundgerüst
            // (components/layout/base.blade.php) und gilt damit auch für die
            // Anmeldeseite. Die ist die wichtigste von allen — dort fängt die
            // Verwechslung an, und wer sich erst live angemeldet hat, merkt
            // es erst hinterher.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn (): string|View => app()->isLocal() ? view('filament.lokal-hinweis') : '',
            )
            ->renderHook(
                PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): string|View => filament()->getCurrentPanel()?->getId() === 'admin' && TicketResource::canCreate()
                    ? view('filament.ticket-anlegen-knopf')
                    : '',
            )
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
                // Muss hier stehen und nicht nur in bootstrap/app.php: Filament
                // baut sich seinen Middleware-Stack selbst und durchläuft die
                // "web"-Gruppe nicht. Ohne diese Zeile liefert das Panel
                // stillschweigend gar keine Sicherheits-Header aus.
                SicherheitsHeader::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                // Gilt auch hier: ein Mitarbeiter, dem ein Administrator ein
                // Passwort gesetzt hat, wechselt es beim ersten Anmelden.
                // Dieselbe Begründung wie im Kundenpanel — nur der Weg, auf
                // dem das Passwort ankommt, ist derselbe.
                PasswortWechseln::class,
            ]);
    }
}
