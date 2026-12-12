<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Filament\Header;

use Capell\Admin\Contracts\AdminTools\HeaderMenuItem;
use Filament\Facades\Filament;
use Override;

/** "Ask Capell AI" in the admin header's Tools menu; it opens the prompt builder mounted at the end of the page. */
final class AskCapellAiHeaderMenuItem implements HeaderMenuItem
{
    #[Override]
    public function key(): string
    {
        return 'ask_ai';
    }

    #[Override]
    public function label(): string
    {
        return __('capell-agent-bridge::admin.prompt_builder_tool');
    }

    #[Override]
    public function render(): string
    {
        if (! Filament::auth()->check()) {
            return '';
        }

        return view('capell-agent-bridge::header.ask-capell-ai-row')->render();
    }
}
