<?php

return [

    /*
     * Token für n8n an /api/v1/… (Header: Authorization: Bearer <TOKEN>).
     * Erzeugen mit:  php artisan ticket:token
     *
     * Bleibt der Wert leer, antwortet die Schnittstelle mit 503 statt jeden
     * hereinzulassen.
     */
    'api_token' => env('TICKET_API_TOKEN', ''),

    /*
     * Eigener Token für die Website nils-digital.de. Erzeugen mit:
     *   php artisan ticket:token --website
     *
     * Getrennt vom Token oben, damit sich jeder der beiden einzeln
     * widerrufen lässt, und weil am Token hängt, welche Quelle ein Ticket
     * trägt: mit diesem hier "website", mit dem oberen "api".
     *
     * Bleibt der Wert leer, gilt einfach nur der obere.
     */
    'api_token_website' => env('TICKET_API_TOKEN_WEBSITE', ''),

    /*
     * Eigener Token für Sunny, unsere Assistentin, am MCP-Server unter /mcp.
     * Erzeugen mit:  php artisan ticket:token --sunny
     *
     * Öffnet NUR /mcp, nicht /api/v1 — und umgekehrt öffnen die beiden
     * Token oben /mcp nicht. Bleibt der Wert leer, ist der MCP-Server zu
     * (503). Siehe docs/sunny.md.
     */
    'api_token_sunny' => env('TICKET_API_TOKEN_SUNNY', ''),

    // Größte Datei, die Sunny über anhang_hochladen anhängen darf (Bytes).
    // base64 macht daraus ein Drittel mehr; post_max_size (deploy/php.ini)
    // muss darüber liegen.
    'sunny_anhang_max_bytes' => (int) env('TICKET_SUNNY_ANHANG_MAX_BYTES', 10 * 1024 * 1024),

    /*
     * Für wen Sunny handelt: die Anmeldeadresse eines aktiven Admins.
     *
     * Leer heißt: der älteste aktive Admin (in der Praxis Nils). Gesetzt,
     * aber nicht zu finden, heißt: der MCP-Server ist zu (503) — lieber
     * gar nicht als für den Falschen.
     */
    'sunny_handelt_fuer' => env('TICKET_SUNNY_HANDELT_FUER', ''),

    /*
     * Unter welchen Hostnamen /mcp antwortet. Sunny ruft über das
     * Docker-Netz http://ticketsystem/mcp; alles, was über Traefik und die
     * öffentliche Domain kommt, wird abgewiesen (Middleware\NurIntern).
     */
    'mcp_hosts' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('TICKET_MCP_HOSTS', 'ticketsystem,localhost,127.0.0.1')),
    ))),

    /*
     * Slug des Projekts, in dem die Anfragen der Website ankommen. Danach
     * zählt GET /api/v1/uebersicht die Zahl "anfragen_offen".
     */
    'anfragen_projekt' => 'anfragen',

];
