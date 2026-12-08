# Schnittstelle für n8n und die Website

Damit lassen sich Tickets von außen anlegen — gedacht für „Mail rein, Ticket
raus" bei Lerndex und Ähnlichem. In v1 ist nur die Schnittstelle gebaut, kein
Workflow.

Zweiter Aufrufer ist die Website `nils-digital.de`: jede Anfrage aus
Kontaktformular und Projektfragebogen kommt als Ticket im Projekt `anfragen`
an (siehe „Die Website als Aufrufer").

Ein dritter Aufrufer hat einen eigenen Weg: Sunny, unsere Assistentin,
arbeitet über den MCP-Server unter `http://ticketsystem/mcp` mit eigenem
Token (`TICKET_API_TOKEN_SUNNY`). Ihr Token öffnet `/api/v1` nicht, und die
beiden Token hier öffnen `/mcp` nicht. Siehe [sunny.md](sunny.md).

## Adresse

n8n läuft auf demselben VPS und im selben Docker-Netz (`n8n_default`). Es
erreicht das Ticketsystem deshalb **intern**:

```
http://ticketsystem/api/v1/tickets
```

Kein Umweg übers öffentliche Internet, kein TLS für diesen Sprung, keine
Abhängigkeit davon, dass die Subdomain gerade erreichbar ist. Von außen ginge
auch `https://intern.nils-digital.de/api/v1/tickets`, dafür gibt es hier aber
keinen Grund.

## Token

Es gibt zwei, einen je Aufrufer:

| Variable | Aufrufer | Quelle am Ticket | Erzeugen |
|---|---|---|---|
| `TICKET_API_TOKEN` | n8n | `api` („Schnittstelle") | `php artisan ticket:token` |
| `TICKET_API_TOKEN_WEBSITE` | Website | `website` („Website") | `php artisan ticket:token --website` |

Den Wert in die `.env` eintragen (auf dem Server `deploy/.env`), danach
`php artisan config:cache` bzw. den Container neu starten. Im Aufruf als
Header mitgeben:

```
Authorization: Bearer <TOKEN>
```

Beide Token öffnen dieselben Adressen. Der Unterschied ist die **Quelle**,
die das Ticket trägt: sie folgt dem Token und lässt sich nicht über ein Feld
im Aufruf setzen. In der Ticketliste lässt sich danach filtern.

Widerrufen heißt: die Zeile leeren oder neu belegen. Der andere Token gilt
unverändert weiter. (Sunnys Token `TICKET_API_TOKEN_SUNNY` gilt hier nicht,
siehe [sunny.md](sunny.md).) Sind **beide** leer, antwortet die Schnittstelle mit
`503` — sie steht also nach einem unvollständigen Deploy nicht offen.

## `GET /api/v1/projects`

Liefert die nicht abgeschlossenen Projekte, damit ein Workflow einen Slug auf
ein Projekt abbilden kann.

```json
{
  "projekte": [
    { "id": 1, "slug": "website", "name": "Website", "kunde": "Lerndex", "kuerzel": "LDX" }
  ]
}
```

## `POST /api/v1/tickets`

| Feld | | Beschreibung |
|---|---|---|
| `projekt` | **Pflicht** | Slug (`website`) oder ID (`1`) |
| `titel` | **Pflicht** | max. 255 Zeichen |
| `beschreibung` | optional | Freitext |
| `prioritaet` | optional | `niedrig` \| `normal` \| `hoch` \| `dringend` (Vorgabe `normal`) |
| `external_ref` | optional | **dringend empfohlen**, siehe unten |
| `absender_email` | optional | wird gespeichert und der Beschreibung vorangestellt |
| `absender_name` | optional | max. 255 Zeichen; wird gespeichert und der Beschreibung vorangestellt |
| `faellig_am` | optional | Datum |

Beispiel:

```bash
curl -X POST https://intern.nils-digital.de/api/v1/tickets \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "projekt": "website",
    "titel": "Kontaktformular meldet einen Fehler",
    "beschreibung": "Beim Absenden erscheint eine leere Seite.",
    "absender_email": "kunde@example.de",
    "prioritaet": "hoch",
    "external_ref": "mail-<message-id>"
  }'
```

Antwort `201`:

```json
{
  "ticket": {
    "id": 6, "kennung": "LDX-5", "titel": "…", "status": "Backlog",
    "prioritaet": "hoch", "kunde": "Lerndex", "projekt": "Website",
    "url": "https://intern.nils-digital.de/tickets/ldx-5-neue-anmeldung-klemmt"
  },
  "neu": true
}
```

Die Adresse entsteht immer aus `APP_URL`, nicht aus dem Host des Aufrufs —
auch wer intern `http://ticketsystem/…` ruft, bekommt die öffentliche Adresse
zurück, die sich im Browser öffnen lässt.

Sie trägt Kennung und Titel, damit man in einer Mail schon vor dem
Klick sieht, worum es geht. Aufgelöst wird nur über die Kennung: ein
umbenanntes Ticket bleibt unter der alten Adresse erreichbar, und die frühere
Form `/tickets/6` funktioniert ebenfalls weiter.

### `external_ref` — bitte immer mitgeben

Der Wert ist eindeutig. Kommt derselbe noch einmal an, wird **kein zweites
Ticket angelegt**; die Antwort ist dann `200` mit `"neu": false` und dem
bestehenden Ticket.

Das ist nicht Feinschliff, sondern notwendig: n8n wiederholt Aufrufe bei
Zeitüberschreitung. Ohne `external_ref` entsteht bei jedem Wiederholungslauf
ein Duplikat, und bei einem Postfach-Abgleich, der stündlich läuft, ist das
binnen eines Tages ein unbenutzbares System.

Als Wert eignet sich die `Message-ID` der Mail — sie ist ohnehin eindeutig und
bleibt über Wiederholungen hinweg gleich.

## `POST /api/v1/mails` — Kundenmails als Ticket

Für den Ablauf „Mail – Eingang“: nach dem Einsortieren jede Kundenmail
hierher. **Nur mit `TICKET_API_TOKEN`** (n8n), das Website-Token wird
abgewiesen. Höchstens 120 Aufrufe je Minute.

| Feld | | Bedeutung |
|---|---|---|
| `message_id` | Pflicht | Gmail-`message_id`. Eindeutig je Mail, schützt vor Doppelten. |
| `thread_id` | Pflicht | Gmail-Verlauf. Folgemails im selben Verlauf gehören zum selben Ticket. |
| `von_email`, `von_name` | | Absender. |
| `antwort_an` | E-Mail | Reply-To. Wird zur Zuordnung genutzt, wenn `von_email` nichts findet. |
| `betreff` | Pflicht | Titel des Tickets, ohne „Re:/AW:/WG:/Fwd:“. |
| `text` | Pflicht, bis 20000 | Mailtext ohne HTML. |
| `empfangen_am` | Datum/Zeit | Steht im Ticket; bei Folgemails der Zeitpunkt des Eintrags. |
| `kategorie` | | `kunde`, `support`, `lead`, `lerndex` (andere Werte gelten wie `kunde`). |
| `unterart` | | Bei `lerndex`: `fehler` (Art Fehler) oder `feedback` (Art Änderung). |
| `projekt` | Slug | Optionale Vorgabe des Projekts; schlägt die Auswahl unten. |
| `zusammenfassung` | bis 2000 | Steht oben in der Beschreibung bzw. im Eintrag. |
| `prioritaet` | `niedrig`, `normal`, `hoch`, `dringend` | Vorgabe `normal`. |
| `frist` | `JJJJ-MM-TT` | Wird die Fälligkeit. |
| `gmail_link` | https | Link zur Mail in Gmail; am Ticket und am Eintrag. |

### Was passiert

1. **`message_id` schon bekannt** (als erste Mail eines Tickets in
   `external_ref` oder als Folgemail): nichts. Antwort `200`,
   `ergebnis: doppelt`, das bestehende Ticket.
2. **Verlauf hat schon ein Ticket:** die Mail kommt als Eintrag „Mail vom
   Kunden“ ins Gespräch des Tickets (intern, mit Absender, Zeitpunkt und
   Gmail-Link). `200`, `ergebnis: angehaengt`.
   - Ist das Ticket abgeschlossen, geht es wieder auf („Offen“, bzw. „In
     Arbeit“, wenn jemand zuständig ist): `wieder_geoeffnet: true`.
   - Wartete es auf den Kunden, kommt es aus der Wartestellung.
   - Ist es archiviert, entsteht ein neues Ticket mit „Folgemail zu NID-54
     (archiviert)“ oben in der Beschreibung: `ergebnis: neu`,
     `verweis_auf: "NID-54"`.
3. **Sonst ein neues Ticket** (`201`, `ergebnis: neu`), Quelle „E-Mail“.
   Beschreibung: Zusammenfassung, Kopf (Von, Antwort an, Empfangen,
   Betreff), dann der Mailtext. `seite` bleibt leer.

### Wie der Kunde erkannt wird

Über `von_email` (sonst `antwort_an`), in dieser Reihenfolge:

1. Kontakte der Kunden
2. Kundenzugänge (Anmelde- und Benachrichtigungsadresse)
3. Haupt- und Rechnungsadresse des Kunden
4. Die **Domain**: Kontakte, Zugänge und Adressen mit `@domain`, und die
   Website des Kunden. Nur wenn das genau einen Kunden ergibt, und **nie bei
   Freemailern** (gmail, googlemail, web.de, gmx, t-online, outlook,
   hotmail, live, icloud, yahoo, aol, posteo, proton …; die Liste steht in
   `Support\Kundenmail::FREEMAILER`).

Groß- und Kleinschreibung zählt nicht. Bei `kategorie: lerndex` ist der Kunde
immer LDX.

### Wie das Projekt gewählt wird

1. `projekt` mitgeschickt und vorhanden: dieses.
2. Kein Kunde erkannt oder `kategorie: lead`: der Eingang (`anfragen`). Ist
   der Absender doch bekannt, verweist das Ticket auf ihn (wie „Als
   Interessent anlegen“, in der Kundenakte unter „Anfragen“).
3. Das **einzige aktive** Projekt des Kunden.
4. Mehrere aktive: das Projekt „Support“ (Slug `support`/`wartung` oder
   Name „Support“), sonst das, in dem zuletzt ein Ticket bewegt wurde.
5. Kein aktives: dieselbe Wahl unter den pausierten.
6. Gar kein Projekt: der Eingang, mit Verweis auf den Kunden.

### Antwort

```json
{
  "ticket": {"id": 812, "kennung": "KEF-14", "titel": "Formular geht nicht", "status": "Backlog",
             "kunde": "Kein Einzelfall", "projekt": "Website", "archiviert": false,
             "url": "https://intern.nils-digital.de/tickets/kef-14-formular-geht-nicht"},
  "ergebnis": "neu",
  "neu": true,
  "kunde_erkannt": true,
  "erkannter_kunde": "Kein Einzelfall",
  "wieder_geoeffnet": false,
  "verweis_auf": null
}
```

`erkannter_kunde` steht auch dann da, wenn das Ticket im Eingang liegt (dann
ist `ticket.kunde` „Eingang“). Fehler bei der Prüfung: `422` mit `errors`.

### Was nicht passiert

- **Nichts geht an den Kunden.** Keine Eingangsbestätigung, keine Glocke,
  keine Mail. Nils (und wer sonst zum Ticket gehört) bekommt eine Glocke:
  „Mail von …“ für ein neues Ticket, „Neue Mail von …“ bzw. „… wieder
  geöffnet“ für eine Folgemail.
- **Das Ticket ist intern**, auch im freigegebenen Projekt des Kunden. Er
  sieht es erst, wenn Nils es im Deck auf „Warten auf Kunde“ setzt. Solange
  er es nicht sieht, meldet ihm auch ein Abschluss nichts.
- **Geantwortet wird aus Gmail.** `antwort_entwerfen` lehnt Tickets aus
  Mails ab; Sunny legt den Entwurf im Gmail-Verlauf an (`thread_id`,
  `gmail_link` stehen in jeder Ticketzeile).

## Fehlerantworten

| Code | Bedeutung |
|---|---|
| `401` | Token fehlt oder stimmt nicht |
| `422` | Projekt unbekannt, oder Pflichtfeld fehlt |
| `429` | mehr als 60 Aufrufe je Minute |
| `503` | kein Token eingerichtet, oder es gibt keine Ticket-Stadien |

## `GET /api/v1/uebersicht`

Was im Ticketsystem los ist — für das Dashboard in der Redaktion der Website.
Nur lesend, hinter demselben Token-Schutz (beide Token gelten).

```json
{
  "offen": 12,
  "wartet_auf_uns": 3,
  "anfragen_offen": 2,
  "neueste": [
    {
      "kennung": "ANF-4",
      "titel": "Neue Website für den Verein",
      "status": "Backlog",
      "kunde": "Eingang",
      "url": "https://intern.nils-digital.de/tickets/anf-4-neue-website-fuer-den-verein",
      "geaendert_am": "2026-10-04T21:40:00+02:00"
    }
  ]
}
```

| Feld | Bedeutung |
|---|---|
| `offen` | alle Tickets, die nicht in einem abschließenden Stadium stehen |
| `wartet_auf_uns` | offen, von außen gekommen (Quelle `kunde` oder `website`) und noch ohne Antwort von uns |
| `anfragen_offen` | offene Tickets im Projekt `anfragen` |
| `neueste` | die zuletzt geänderten Tickets, **höchstens zehn**, jüngstes zuerst; ohne Tickets eine leere Liste |
| `neueste[].url` | öffentliche Adresse aus `APP_URL` |
| `neueste[].geaendert_am` | ISO 8601 mit Zeitzone |

Die drei Zahlen sind immer ganze Zahlen, nie `null`. Die Website wird genau
gegen diese Form gebaut: nichts umbenennen, Neues nur dazustellen.

`wartet_auf_uns` folgt derselben Regel wie die stündliche Erinnerung des
Planers (`Ticket::scopeWartetAufUns`): „Antwort" ist ein Kommentar von uns,
bei dem „Interne Notiz" ausgeschaltet ist. Eine interne Notiz zählt nicht.
Der einzige Unterschied: die Übersicht zählt ab der ersten Minute, gemahnt
wird erst nach 24 Stunden. Das gilt auch für Anfragen der Website — wer per
Mail geantwortet hat, hält das am Ticket mit einem nicht-internen Kommentar
fest oder schließt es, sonst zählt es weiter.

## Die Website als Aufrufer

Die Website ruft `POST http://ticketsystem/api/v1/tickets` mit dem Token aus
`TICKET_API_TOKEN_WEBSITE` und schickt:

| Feld | Inhalt |
|---|---|
| `projekt` | `anfragen` |
| `titel` | Betreff und Name |
| `beschreibung` | Name, Herkunft, Nachricht, Link in die Redaktion der Website |
| `absender_email` | Adresse der anfragenden Person |
| `absender_name` | ihr Name (optional) |
| `external_ref` | `website-anfrage-{id}` |

Aus der Antwort liest sie `ticket.kennung` und `ticket.url` und speichert
beides an der Anfrage. Diese beiden Felder, die Wiedererkennung über
`external_ref` und die Felder oben sind damit Vertrag: neue Felder nur
optional, nichts davon umbenennen.

Das Projekt `anfragen` gehört zum Kunden „Eingang" (Kürzel `ANF`) und ist im
Kundenbereich nicht sichtbar.

**Spam wird kein Ticket.** Enthält eine Anfrage der Website kyrillischen Text
(Titel, Beschreibung oder Name) oder einen Link im Namen, antwortet die
Schnittstelle mit 422 „Als Spam verworfen." und legt nichts an; der Grund
steht im Laravel-Log. Dieselben Regeln prüft schon die Website selbst — das
hier ist das zweite Netz, nachdem im Oktober 2026 zweimal Dutzende russische
Betrugsanfragen als Tickets angekommen sind. Die Anfrage bleibt in der
Redaktion der Website als nicht übergeben stehen. Für n8n gilt die Regel
nicht.

### Aus einer Anfrage wird ein Kunde

Am Ticket steht für Administratoren der Knopf **„Als Interessent anlegen"**,
sobald ein Absender hinterlegt ist. Er legt einen Kunden mit dem Stand
„Am Kai" (`interessent`) und einen Kontakt mit Name und Adresse an; beides
ist aus dem Ticket vorbelegt, das Kürzel wird vorgeschlagen.

Ist die Absenderadresse schon bei einem Kunden bekannt (als Kontakt oder als
Adresse des Kunden), wird stattdessen die Zuordnung zu diesem Kunden
angeboten.

**Das Ticket zieht dabei nicht um.** Es bleibt `ANF-…` mit derselben Adresse
— die Website hat beides gespeichert. Ticket und Kunde verweisen aufeinander
(`tickets.interessent_id`): am Ticket steht „Daraus wurde", in der Kundenakte
„Entstanden aus".

## Skizze für den Workflow

1. **Gmail/IMAP Trigger** — Postfach abfragen
2. **Switch** — nach Absender oder Betreff entscheiden, welches Projekt
3. **HTTP Request** — `POST http://ticketsystem/api/v1/tickets`, Header mit
   Token, `external_ref` auf die Message-ID
4. optional **Telegram** — Bescheid geben, dass ein Ticket entstanden ist

Das entspricht dem Muster aus
`lerndex_redesign/n8n/lerndex-formulare.workflow.json`, nur dass das Ziel
nicht Gmail plus Google Sheet ist, sondern dieses Ticketsystem.
