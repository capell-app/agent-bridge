<?php

declare(strict_types=1);

return [
    'capabilities' => [
        'label' => 'Agent Bridge: Veröffentlichungsfunktionen registriert',
        'passed' => 'Alle :count Veröffentlichungs- und Website-Funktionen stehen im Capell AI Command Centre zur Verfügung.',
        'failed' => ':count Veröffentlichungs- und Website-Funktionen sind nicht registriert, daher kann das Capell AI Command Centre sie nicht anbieten.',
        'remediation' => 'Prüfen Sie, ob Agent Bridge installiert und aktiviert ist, und leeren Sie anschließend den Anwendungs-Cache.',
    ],
];
