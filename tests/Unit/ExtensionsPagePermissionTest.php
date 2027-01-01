<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AgentBridge\Capabilities\BuiltInAgentBridgeCapabilityProvider;

// Bug this would catch: the admin renames its permission, and an assistant goes on asking for the old one.
it('asks for the permission of the Extensions page', function (): void {
    expect(BuiltInAgentBridgeCapabilityProvider::EXTENSIONS_PAGE_PERMISSION)->toBe(ExtensionsPage::MANAGE_PERMISSION);
});
