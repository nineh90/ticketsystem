<?php

/**
 * Nur was von Livewires Vorgabe abweicht; der Rest kommt aus dem Paket.
 */
return [
    'temporary_file_upload' => [
        // Vorgabe sind 12 MB, wir sagen überall 16 (Anhangfeld::MAX_KB, passend
        // zu upload_max_filesize in deploy/php.ini). Eine Datei dazwischen
        // scheiterte, bevor das Formular sie überhaupt zu sehen bekam.
        'rules' => ['required', 'file', 'max:16384'],
    ],
];
