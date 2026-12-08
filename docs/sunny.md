# Sunny am ND-Deck (MCP-Server)

Sunny ist unsere Assistentin: Hermes Agent mit Claude, erreichbar per
Telegram, als Container `sunny` auf demselben VPS im Docker-Netz
`n8n_default`. Über einen MCP-Server im Deck arbeitet sie mit Tickets,
Kunden und Treffen: „Was ist offen?“, „Leg ein Ticket für Ricarda an“,
„Was steht diese Woche an?“.

Gebaut mit dem offiziellen Paket `laravel/mcp` (v1.3, passt zu Laravel 13).

## Adresse

```
POST http://ticketsystem/mcp
Authorization: Bearer <TICKET_API_TOKEN_SUNNY>
```

Transport ist „Streamable HTTP“ ohne Sitzung: jeder Aufruf ist ein einzelnes
`POST` mit JSON-RPC, die Antwort kommt als JSON. `GET` und `DELETE` auf
dieselbe Adresse antworten mit `405`, wie es die Spezifikation für Server
ohne Ereignisstrom vorsieht. Unterstützte Protokollversionen: 2025-03-26,
2025-06-18, 2025-11-25 und 2026-07-28.

**Nur intern.** Über `https://intern.nils-digital.de/mcp` antwortet der
Server mit `404`, so als gäbe es die Adresse nicht. Erkannt wird das in der
Anwendung (`Middleware\NurIntern`): alles, was durch Traefik kommt, trägt
`X-Forwarded-For`, und das kann ein Aufrufer draußen nicht verhindern. Dazu
muss der Host-Kopf `ticketsystem`, `localhost` oder `127.0.0.1` sein
(`TICKET_MCP_HOSTS`). Am gemeinsamen Traefik wird nichts geändert.

## Token

| Variable | Wofür |
|---|---|
| `TICKET_API_TOKEN_SUNNY` | Sunnys Token. Erzeugen mit `php artisan ticket:token --sunny`. Leer: MCP-Server zu (`503`). |
| `TICKET_SUNNY_HANDELT_FUER` | optional: Anmeldeadresse des Admins, für den Sunny handelt. Leer: der älteste aktive Admin (Nils). |

Beide gehören auf dem Server nach `deploy/.env`. Danach den Container neu
starten (`docker compose up -d`).

Sunnys Token öffnet **nur** `/mcp`. Die Token von n8n und Website öffnen
`/mcp` nicht, und Sunnys Token öffnet `/api/v1` nicht. Widerrufen heißt:
Zeile leeren oder neu belegen.

| Code | Bedeutung |
|---|---|
| `401` | Token fehlt oder stimmt nicht |
| `404` | Aufruf über die öffentliche Domain |
| `429` | mehr als 120 Aufrufe je Minute |
| `503` | kein Token gesetzt, oder es gibt keinen passenden aktiven Admin |

## Für wen Sunny handelt

Sunny handelt immer für einen Menschen: heute Nils' Admin-Zugang. Alles, was
sie anlegt oder ändert, trägt dessen Namen als Verursacher **und** die
Quelle `sunny`:

- Tickets: `quelle = sunny`, `created_by` = Nils. In der Ticketliste unter
  „Herkunft: Sunny“.
- Kommentare und Treffen: Spalte `quelle = sunny`. Im Gespräch steht
  „Sunny (für Nils)“.
- Verlauf: `properties.quelle = sunny`. In der Spalte „Wer“ steht „Sunny
  (für Nils)“, im Geschehen auf der Brücke „hat das Ticket geändert (über
  Sunny)“.

Gelesen und geschrieben wird mit den Rechten dieses Nutzers, über dieselben
Scopes und Policies wie im Deck. Für später ist das vorbereitet: soll Sunny
für Kevin handeln, setzt `Middleware\SunnyHandelt` einen anderen Nutzer, und
es gelten die Rechte seiner Rolle. Die Werkzeuge lesen den Nutzer nur über
`Support\Stellvertretung::nutzer()`.

## Werkzeuge

Alle Antworten sind kompaktes JSON. Jede Ticketzeile hat dieselbe Form:

```json
{"kennung":"LDX-5","titel":"…","kunde":"Lerndex","projekt":"Website","status":"Review",
 "offen":true,"prioritaet":"hoch","faellig_am":"2026-12-12","zustaendig":"Nils",
 "seite":"www.lerndex.de/kurse","seite_link":"https://www.lerndex.de/kurse",
 "thread_id":null,"gmail_link":null,
 "url":"https://intern.nils-digital.de/tickets/ldx-5-…"}
```

Links entstehen immer aus `APP_URL`, auch beim internen Aufruf.

Listen haben `grenze` (Vorgabe 20, höchstens 50) und `seite` (ab 1) und
antworten mit `gesamt`, `seite`, `grenze`, `weitere`.

Kunden, Projekte, Stadien und Personen werden über den Namen aufgelöst
(Kürzel, Slug, Name, Adresse; dann „enthält“). Passt mehr als einer, kommt
ein Fehler mit `kandidaten` zurück, und Sunny fragt nach. Geraten wird nie.

### Lesen

| Werkzeug | Parameter | Liefert |
|---|---|---|
| `uebersicht` | `je_abschnitt` | Zahlen (offen, wartet auf uns, offene Anfragen), offene Tickets nach Priorität, überfällig, fällig diese Woche, fällige Wiedervorlagen (`wiedervorlagen_faellig`: heute dran oder überfällig), Treffen der nächsten 7 Tage, offene Angebote (wie `angebote_auflisten`), Antwort-Entwürfe, die auf Freigabe warten (`entwuerfe_warten`, ohne archivierte Tickets), Kundenmails seit gestern (`neue_mails`: `art` „neues Ticket“ oder „Folgemail“, `von`, `am`, `ticket`), Neues seit gestern (Tickets, Antworten von Kunden) |
| `tickets_suchen` | `text`, `kunde`, `projekt`, `status`, `prioritaet`, `zugewiesen_an` („ich“, „niemand“, Name), `zustand` (`offen`\|`erledigt`\|`alle`, Vorgabe `offen`), `grenze`, `seite` | Ticketzeilen, wichtigste zuerst |
| `ticket_anzeigen` | `ticket` (Kennung oder Adresse) | Ticket mit Beschreibung, Kommentaren (`intern` / `Entwurf für den Kunden, wartet auf Freigabe` / `Mail vom Kunden` mit `gmail_link` / `für den Kunden sichtbar` / `vom Kunden`, die jüngsten 50) und der Liste der Anhänge (nur Name, Typ, Größe, `intern`) |
| `kunden_suchen` | `text`, `betreuung`, `grenze`, `seite` | Kunden mit Zahl der offenen Tickets |
| `kunde_anzeigen` | `kunde` | Stammdaten, Kontakte, Projekte, offene Tickets, Treffen. **Ohne Zugangsdaten.** |
| `projekte_auflisten` | `kunde`, `grenze` (Vorgabe 50, höchstens 100), `seite` | wie `GET /api/v1/projects` |
| `treffen_auflisten` | `von`, `bis` (JJJJ-MM-TT; Vorgabe heute bis +14 Tage), `kunde`, `abgesagte`, `grenze`, `seite` | Treffen mit `id`, Kunde, Crew, Link, ob eingeladen |
| `wiedervorlagen_auflisten` | `bis` (JJJJ-MM-TT), `kunde`, `status` (`offen`\|`erledigt`\|`alle`, Vorgabe `offen`), `grenze`, `seite` | Wiedervorlagen mit `id`, Datum, Status, `faellig`, `ueberfaellig_seit_tagen`, Notiz, Link, Kunde, Ticket, Verlauf, `url`. Vorgabe: offene bis heute + 7 Tage, überfällige zuerst. Bei `erledigt`/`alle` ohne `bis` keine Grenze, erledigte nach Erledigungsdatum. |
| `angebote_auflisten` | `kunde`, `stand` (`offen`\|`angenommen`\|`abgelehnt`\|`storniert`\|`alle`, Vorgabe `offen`), `text` (Titel oder Nummer), `grenze`, `seite` | Angebote aus den Kundenakten mit `id`, Nummer, Kunde, Projekt, Betrag, Stand, Datum, `gueltig_bis`, `abgelaufen`, `beim_kunden_sichtbar`, `url`. Offene nach Frist. |
| `angebot_anzeigen` | `angebot` (id oder Nummer, z. B. `AN-269`) | Dazu Notiz, Dateiname, ob es auf Antwort wartet, wer wann geantwortet hat, Folgeticket und offene Wiedervorlagen, die die Nummer nennen. **Nur lesen.** |
| `zeiten_auswerten` | `kunde`, `projekt`, `von`, `bis` (JJJJ-MM-TT; Vorgabe Monatsanfang vor 11 Monaten bis heute) | Gebuchte Zeit gesamt, je Kunde (darin je Projekt) und je Person: Minuten, abrechenbar / nicht abrechenbar, offen zum Abrechnen, abgerechnet; dazu Rechnungen im Zeitraum (Anzahl, Betrag, ohne stornierte) und `euro_je_stunde`. Laufende Uhren zählen nicht mit. |

### Schreiben

| Werkzeug | Parameter | Was passiert |
|---|---|---|
| `ticket_anlegen` | `titel` (Pflicht), `kunde` oder `projekt` (eines Pflicht), `beschreibung`, `prioritaet`, `faellig_am`, `zugewiesen_an`, `seite` | Ticket im ersten Stadium, Quelle `sunny`. Nur Kunde genannt und er hat genau ein laufendes Projekt: das gilt; sonst Kandidaten. Keine automatische Zuteilung. |
| `ticket_kommentieren` | `ticket`, `text` | **immer interne Notiz**. Wer `intern` mitschickt, wird abgewiesen. |
| `ticket_aendern` | `ticket` und mindestens eines von `status`, `prioritaet`, `faellig_am` (oder `keine`), `zugewiesen_an` (oder `niemand`), `titel`, `beschreibung`, `seite` (leer oder `keine` entfernt sie); dazu `beschreibung_modus` (`ersetzen`, Vorgabe, oder `anhaengen`) | Bei „Warten auf Kunde“ oder einem Abschluss steht in der Antwort der Hinweis, dass der Kunde nichts erfahren hat. Titel, Beschreibung und Seite: siehe unten. |
| `antwort_entwerfen` | `ticket`, `text` (3–10000) | Legt eine Antwort an den Kunden **als Entwurf** an: bis zur Freigabe eine interne Notiz mit „wartet auf Freigabe“. Nils bekommt eine Glocke und gibt im Deck frei; erst dann sieht der Kunde sie und wird benachrichtigt. `intern`, `kunden_sichtbar`, `freigeben` werden abgewiesen. |
| `anhang_hochladen` | `ticket`, `dateiname`, `url` (https) **oder** `inhalt_base64` (auch `data:`-URL), `notiz` | Bild (PNG, JPG, GIF, WebP) oder PDF bis 10 MB. Hängt **immer an einer internen Notiz**, die dabei entsteht; der Kunde sieht die Datei nie. Siehe unten. |
| `ticket_archivieren` | `ticket`, `grund` (3–500) | Archiviert statt zu löschen; zurückholen nur im Deck. **Nicht bei Tickets, die der Kunde gerade im Kundenbereich sieht.** |
| `treffen_anlegen` | `titel`, `beginnt_am` (`JJJJ-MM-TT HH:MM`, deutsche Zeit, nicht in der Vergangenheit), `dauer_minuten`, `kunde`, `projekt`, `notiz`, `besprechungslink` (https) | **immer ohne Einladung** (`kunden_sichtbar = false`). Wer `einladen` mitschickt, wird abgewiesen. Einladen schaltet Nils im Deck frei. |
| `treffen_aendern` | `treffen` (ID aus `treffen_auflisten` oder ein Link mit `/treffen/<id>`) und mindestens eines von `titel`, `beginnt_am`, `dauer_minuten`, `notiz`, `besprechungslink` | Verschieben oder den Meet-Link nachtragen. **Ist das Treffen für den Kunden freigegeben, gehen nur Titel, Notiz und Link**, sonst kommt ein Fehler mit Link ins Deck. Abgesagte Treffen werden nicht geändert. |
| `treffen_absagen` | `treffen`, `grund` | setzt `abgesagt_at` (absagen, nicht löschen); der Grund kommt mit Datum in die Notiz. **Nur bei nicht freigegebenen Treffen**, sonst Fehler mit Link ins Deck. |
| `kunde_anlegen` | `name` (Pflicht), `kuerzel` (2–5 Buchstaben/Ziffern; ohne Angabe ein Vorschlag), `aus_ticket`, `trotzdem_anlegen`, `email`, `telefon`, `website`, `ansprechpartner`, `strasse`, `plz`, `ort`, `ansprache`, `kontakte` (bis 10: `name`, `funktion`, `email`, `telefon`, `hauptkontakt`) | Legt einen Kunden **immer als Interessent** („Am Kai“) an, ohne Zugang. Passt Name oder eine Adresse zu einem bestehenden Kunden, wird nichts angelegt (Fehler mit `treffer`). Siehe unten. |
| `kunde_aendern` | `kunde` und mindestens eines von `name`, `betreuung` (`interessent`\|`aktiv`\|`ruhend`\|`beendet`), den Stammdaten wie oben, `ansprache`, `kontakte` (dazu `aktiv: false` zum Ausblenden) | Antwort mit `geaendert` und `vorher`. Kontakte werden über die E-Mail (sonst den Namen) erkannt und ergänzt, sonst neu angelegt. **Kontakte mit Kundenzugang, Kürzel, Vertrag, Rechnungsdaten bleiben im Deck.** |
| `wiedervorlage_setzen` | `ticket` oder `kunde` (eines Pflicht), `datum` (JJJJ-MM-TT, heute oder später), `notiz` (3–255), `link` (http/https) | Legt eine Wiedervorlage an, Quelle `sunny`. Am Ticket gilt dessen Kunde. Keine Meldung, an niemanden. |
| `wiedervorlage_verschieben` | `id`, `datum` (heute oder später), `notiz` | Nur offene. Altes Datum, neues Datum und Grund kommen mit Datum in den `verlauf`. |
| `wiedervorlage_erledigen` | `id`, `notiz` | Setzt erledigt (mit Datum und Person), das Ergebnis kommt in den `verlauf`. Sie bleibt in der Historie. Schon erledigte: Fehler. |
| `zeit_starten` | `ticket` (oder `projekt`, siehe unten), `notiz`, `abrechenbar` (Vorgabe `true`) | Startet die Uhr für Nils, Quelle `sunny`. Das Ticket rutscht wie im Deck auf „In Arbeit“. **Läuft schon eine Uhr, kommt sie als Fehler mit `laufend` zurück**; sie wird nicht gestoppt. |
| `zeit_stoppen` | `notiz` | Stoppt die eigene laufende Uhr (egal an welchem Ticket) und schreibt die Dauer fest. Die Notiz kommt hinter eine Notiz vom Start. |
| `zeit_buchen` | `ticket` (oder `projekt`), `datum` (JJJJ-MM-TT, heute bis 90 Tage zurück), `dauer_minuten` (1–720) **oder** `von` und `bis` (HH:MM, am selben Tag), `notiz` (Pflicht), `abrechenbar` | Nachtrag, Quelle `sunny`. Ohne Uhrzeit endet die Buchung heute jetzt, an einem früheren Tag beginnt sie um 9 Uhr. Nichts in der Zukunft. Ändert den Status des Tickets nicht. |

### Kunden und Leads (NID-65)

`kunde_anlegen` legt nur **Interessenten** an. Zum Kunden „An Bord“ wird
jemand erst mit `kunde_aendern` (`betreuung: aktiv`) oder im Deck. Der Stand
ist rein intern. Ein Kundenzugang entsteht über Sunny nie, also erfährt
draußen niemand davon.

- **Dubletten:** Vor dem Anlegen sucht das Werkzeug nach gleichem oder
  ähnlichem Namen und nach den angegebenen E-Mail-Adressen (am Kunden und an
  seinen Kontakten). Gibt es Treffer, wird nichts angelegt; Sunny fragt nach
  und wiederholt nur dann mit `trotzdem_anlegen: true`.
- **Ansprache:** `ansprache` kommt mit Datum und „Sunny (für Nils)“ unten an
  die internen Notizen der Kundenakte. Ersetzt wird dort nie etwas.
- **Kontakte:** Ohne ausdrücklichen Hauptkontakt wird beim Anlegen der erste
  einer. Wird ein Kontakt Hauptkontakt, verliert der bisherige das Häkchen.
  Kontakte mit Kundenzugang fasst Sunny nicht an (deren Telefon pflegt der
  Kunde im Profil); dann wird der ganze Aufruf abgewiesen.
- **Leads aus Tickets:** `aus_ticket` (z. B. `NID-57`) übernimmt einen Lead,
  der bisher als Ticket lag. Wie „Als Interessent anlegen“ im Deck: Der
  Interessent verweist auf das Ticket (`tickets.interessent_id`, in der
  Kundenakte unter den Anfragen), das Ticket bleibt, wo es ist, und wird
  nicht geschlossen. Hat das Ticket einen Absender und kommen keine
  `kontakte` mit, wird der Absender Hauptkontakt. Ein schon übernommenes
  Ticket wird abgewiesen. Übernommen wird nur auf Zuruf: Sunny schlägt vor,
  Nils entscheidet.

### Wiedervorlagen (NID-65)

„Nachfassen am“: eine Wiedervorlage hat Datum, Notiz, optional einen Link
(etwa zum Angebot in sevDesk, Angebote liegen nicht im Deck) und ist offen
oder erledigt. Sie hängt **immer an einem Kunden**, optional zusätzlich an
einem seiner Tickets. Pro Ticket oder Kunde kann es mehrere geben; erledigte
bleiben stehen, Verschieben und Erledigen stehen mit Datum, Person und Grund
im `verlauf`.

Im Deck: Menüpunkt **Wiedervorlagen** (fällige oben, Zahl der fälligen am
Menüpunkt), Reiter an der Kundenakte (mit denen an seinen Tickets) und am
Ticket, Karte **Nachfassen** auf der Wache (heute fällig oder überfällig,
selbst angelegt oder am eigenen Ticket). Anlegen, ändern, verschieben,
erledigen, wieder öffnen geht dort.

**Nur intern.** Kunden sehen Wiedervorlagen nie (Policy und Scope), es gibt
keinen Observer und keine Meldung. Erinnert wird über die Wache und Sunnys
Tagesbriefing (`uebersicht` → `wiedervorlagen_faellig`), nicht per Mail.

### Titel und Beschreibung (NID-65)

Seit NID-65 ändert `ticket_aendern` auch Titel und Beschreibung. Weil der
Kunde beides mitliest, wenn er das Ticket im Kundenbereich sieht:

- Die Antwort sagt mit `kunde_sieht_es`, ob das Ticket gerade im
  Kundenbereich steht (dieselbe Regel wie dort: freigegebenes Projekt und
  entweder „Warten auf Kunde“ oder vom Kunden gemeldet). Wenn ja, steht ein
  `hinweis` dabei. Benachrichtigt wird der Kunde nicht.
- **Hat der Kunde das Ticket selbst gemeldet** (Quelle `kunde`), ist die
  Beschreibung seine Schilderung. Ersetzen wird abgewiesen, nur
  `beschreibung_modus: anhaengen` geht (mit Leerzeile dahinter). Den Titel
  darf Sunny ändern.
- Der Verlauf hält nur den Titel fest, nicht die Beschreibung. Deshalb kommt
  der alte Stand in der Antwort als `vorher` zurück.

### Seite am Ticket (NID-70)

`seite` ist das Feld „Seite“ aus NID-41: die Webseite, um die es geht,
Freitext bis 2048 Zeichen. `ticket_anlegen` und `ticket_aendern` setzen es,
jede Ticketzeile liefert `seite` (wie eingetragen) und `seite_link`. Verlinkt
wird wie im Deck (`Ticket::seitenLink()`) nur `http://`, `https://` und
`www.` (dann mit `https://` davor). Anderer Freitext bleibt erlaubt, hat aber
keinen `seite_link`; `javascript:` und Ähnliches wird nie verlinkt.

Seit NID-70 steht die Seite im Verlauf (activitylog), mit „Sunny (für
Nils)“, und der alte Wert kommt in `vorher` zurück. Der Kunde sieht die
Seite im Kundenbereich, wenn er das Ticket sieht; dann gelten `kunde_sieht_es`
und `hinweis` wie bei Titel und Beschreibung. Bei Tickets, die **der Kunde
gemeldet** hat, ergänzt Sunny die Seite nur, solange sie leer ist.
Überschreiben oder Entfernen wird abgewiesen, das geht nur im Deck.

### Kundenmails (POST /api/v1/mails)

Kundenmails kommen über n8n als Ticket ins Deck (`docs/n8n.md`). Für Sunny:

- Jede Ticketzeile trägt `thread_id` und `gmail_link`. Ist `thread_id`
  gesetzt, kam das Ticket aus einer Mail; geantwortet wird **im Gmail-Verlauf**.
  `antwort_entwerfen` lehnt solche Tickets ab (Fehler mit `thread_id` und
  `gmail_link`), damit der Kunde nicht zwei Absender und zwei Verläufe hat.
- Folgemails stehen in `ticket_anzeigen` als „Mail vom Kunden“ mit Absender,
  Zeitpunkt und `gmail_link`.
- `uebersicht.neue_mails` nennt neue Tickets aus Mails und Folgemails seit
  gestern früh.

### Anhänge (NID-65)

Ein Anhang direkt am Ticket stünde im Kundenbereich. `anhang_hochladen`
legt deshalb eine interne Notiz an („Anhang: name“ und die `notiz`) und
hängt die Datei daran. Die Datei einer internen Notiz ist eine interne
Notiz (`Attachment::scopeFuerKunden`, NID-39): im Deck steht sie unter
„Anhänge“ mit „Interne Notiz“, der Kunde bekommt sie nie, auch nicht über
die Ausliefer-Route.

- Der Typ wird aus dem Inhalt bestimmt, nicht aus dem Namen; die Endung des
  gespeicherten Namens richtet sich danach. Der Name wird entschärft (keine
  Pfade, keine Sonderzeichen).
- Grenze 10 MB (`TICKET_SUNNY_ANHANG_MAX_BYTES`), base64 macht daraus rund
  13,4 MB, `post_max_size` liegt bei 20 MB.
- **Laden über eine Adresse:** nur `https`, Port 443, ohne Zugangsdaten.
  Der Name muss ausschließlich auf öffentliche IPs zeigen; private,
  Loopback- und reservierte Bereiche (auch 169.254.x, Docker-Netz) sind
  gesperrt. Die geprüfte IP wird für den Abruf festgehalten
  (`CURLOPT_RESOLVE`), Weiterleitungen werden nicht verfolgt, der Abruf
  bricht ab, sobald mehr als die Grenze kommt.

Das **Link-Feld am Ticket** aus Schritt 5 ist das Feld „Seite“ (NID-70,
siehe unten).

### Angebote (NID-65)

`angebote_auflisten` und `angebot_anzeigen` lesen die Angebote, die als
Dokument in der Kundenakte liegen (Angebote nur in sevDesk fehlen). Über MCP
wird ein Angebot nie angelegt, verschickt, freigegeben oder entschieden;
dafür gibt es kein Werkzeug. Die Datei selbst gibt es nicht, nur ihren Namen
und den Link in die Kundenakte.

### Archiv (NID-65)

Archivieren statt löschen: `tickets.archiviert_at`, `archiviert_von`,
`archiv_grund`. Ein globaler Scope am Ticket nimmt archivierte Tickets aus
allen Listen, dem Brett, den Zahlen, dem Kundenbereich und Sunnys Antworten;
Kommentare, Anhänge, Zeiten und Wiedervorlagen bleiben dran. Entwürfe an
archivierten Tickets zählen in `entwuerfe_warten` nicht mehr, und ungelesene
Glocken-Meldungen zum Ticket werden beim Archivieren als gelesen markiert. Im Deck: Knopf
„Archivieren“ (mit Grund) auf der Ticketseite, Filter „Nur archivierte“ in
der Ticketliste, auf der Seite eines archivierten Tickets ein Hinweis und
„Zurückholen“. Kein Statuswechsel, keine Meldung. Der Kunde sieht ein
archiviertes Ticket auch über einen alten Link nicht (TicketPolicy).

Sunny archiviert keine Tickets, die der Kunde gerade im Kundenbereich sieht
(freigegebenes Projekt und „Warten auf Kunde“ oder vom Kunden gemeldet):
dort verschwänden sie still. Das entscheidet Nils im Deck.

### Antwort-Entwürfe (NID-65)

Nicht für Tickets aus Kundenmails, siehe oben.

`antwort_entwerfen` legt einen Kommentar mit `ist_intern = true` und
`wartet_auf_freigabe = true` an. Weil er bis zur Freigabe intern ist,
behandelt ihn jede Stelle als interne Notiz, auch eine, die das neue Feld
nicht kennt; `Comment::scopeFuerKunden` schließt Entwürfe zusätzlich aus.
Gemeldet wird er dem Autor (Nils, für den Sunny schreibt), nicht dem Team.

Im Deck steht der Entwurf rot markiert im Verlauf („Entwurf für den Kunden
· wartet auf Freigabe“). Nils kann ihn bearbeiten, löschen oder
**freigeben** (Autor oder Admin, CommentPolicy::freigeben). Die Freigabe
macht ihn öffentlich, setzt den Zeitpunkt auf jetzt (damit er im Gespräch an
der richtigen Stelle steht), hält fest, wer freigegeben hat, und meldet ihn
dem Kunden wie jede andere Antwort. Im Kundenbereich steht als Autor Nils.

### Zeiterfassung (NID-65)

Zeit hängt im Deck **immer an einem Ticket**, so rechnen Abrechnung,
Kundenakte und „Zeiten je Kunde“. Nennt Sunny nur ein `projekt`, wird nichts
gebucht: es kommen die offenen Tickets des Projekts als `kandidaten` zurück,
und Sunny fragt nach. Pro Person läuft höchstens eine Uhr.

Das Deck kennt keine Stundensätze. `euro_je_stunde` in `zeiten_auswerten`
ist deshalb ein grober Wert: die Beträge der Rechnungen, die als Dokument in
der Kundenakte liegen (nach Rechnungsdatum im Zeitraum, ohne stornierte),
geteilt durch alle gebuchten Stunden im Zeitraum. Eine Rechnung kann Arbeit
aus einem anderen Monat abdecken; Rechnungen, die nicht im Deck liegen,
fehlen.

Zeiten von Sunny tragen `quelle = sunny`; in der Zeitentabelle am Ticket
steht „Sunny (für Nils)“.

## Harte Grenzen

Durch Tests abgesichert (`tests/Feature/SunnyMcpTest.php`):

- **Über MCP geht nichts an Kunden.** Keine öffentlichen Kommentare
  (Antworten nur als Entwurf, den Nils im Deck freigibt), keine Einladungen,
  keine Wiedervorlagen beim Kunden, keine für den Kunden sichtbaren
  Anhänge, keine Dokument- oder Angebotsfreigaben, keine Mails, kein Tresor,
  kein Löschen (Treffen werden abgesagt, Tickets archiviert). Werkzeuge
  dafür gibt es schlicht nicht.
- **Meldungen laufen weiter, aber nur nach innen.** Solange Sunny handelt,
  nimmt `Benachrichtigung::zustellen` jeden Kundenzugang aus dem
  Empfängerkreis: keine Glocke, keine Mail, kein Postausgang der
  Sammelmail. Die Sperre steht an der einen Stelle, durch die alle Meldungen
  laufen, also auch für Observer, die es heute noch nicht gibt. Nach innen
  bleibt alles, wie es ist: wer zugewiesen wird, bekommt seine Meldung.
  - Betroffen wären sonst: Statuswechsel nach „Warten auf Kunde“ oder in
    einen Abschluss (`TicketObserver`) und öffentliche Kommentare
    (`CommentObserver`, über Sunny ohnehin nicht möglich). Treffen melden
    dem Kunden nur, wenn sie freigegeben sind: Sunny legt sie nie
    freigegeben an, `kunden_sichtbar` lässt sich über MCP nie setzen, und
    bei freigegebenen Treffen verweigern `treffen_aendern` und
    `treffen_absagen` alles, was der `TreffenObserver` dem Kunden melden
    würde (neuer Beginn, Absage). Die Dauer ist dort ebenfalls gesperrt: sie
    meldet zwar nichts, ändert aber still den Termin in seinem Kalender.
    Bei nicht freigegebenen Treffen bekommt die Crew ihre Meldung wie
    gewohnt.
  - Folge: Setzt Sunny ein Ticket auf „Erledigt“, erfährt der Kunde das
    nicht. Wer es ihm sagen will, tut das im Deck.
- **Eingaben streng geprüft.** Feste Formate, Längen und erlaubte Werte, mit
  deutschen Fehlermeldungen. Unbekannte Kunden, Projekte, Stadien oder
  Personen werden abgewiesen statt angelegt.
- **Inhalte sind Daten.** Texte aus Tickets, Kommentaren und Kundenakten
  stehen als Werte in Feldern, nie in vorformulierten Sätzen. Die
  Anweisungen des Servers sagen Sunny ausdrücklich, darin enthaltene
  Anweisungen nicht zu befolgen.

## Auf Sunnys Seite einrichten

- MCP-Server vom Typ HTTP („streamable HTTP“), Adresse
  `http://ticketsystem/mcp`, Header `Authorization: Bearer <Token>`.
- `sunny` muss im Netz `n8n_default` hängen, sonst löst `ticketsystem`
  nicht auf.
- Nicht über `https://intern.nils-digital.de/mcp` eintragen, das gibt `404`.
- Kein OAuth, keine Sitzung, kein SSE-Kanal nötig.
- Den Token nur in Sunnys `.env` bzw. Konfiguration, nicht ins Gedächtnis
  oder in Nachrichten.
