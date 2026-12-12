@php
    use Filament\Support\Icons\Heroicon;
@endphp

{{-- A row in the admin header's Tools menu. The prompt builder itself is mounted once at the end of the page. --}}
<x-filament::dropdown.list.item
    :icon="Heroicon::OutlinedChatBubbleLeftEllipsis"
    x-on:click="close(); $dispatch('capell-agent-bridge-open-prompt-builder')"
    title="{{ __('capell-agent-bridge::admin.prompt_builder_tooltip') }}"
    data-capell-agent-bridge-ask-ai
>
    {{ __('capell-agent-bridge::admin.prompt_builder_tool') }}
</x-filament::dropdown.list.item>
