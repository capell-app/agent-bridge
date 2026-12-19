<?php

declare(strict_types=1);

return [
    'capabilities' => [
        'label' => 'Agent Bridge: publishing capabilities registered',
        'passed' => 'All :count publishing and site capabilities are available in the Capell AI Command Centre.',
        'failed' => ':count publishing and site capabilities are not registered, so the Capell AI Command Centre cannot offer them.',
        'remediation' => 'Check that Agent Bridge is installed and enabled, then clear the application cache.',
    ],
];
