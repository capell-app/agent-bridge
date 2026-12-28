<?php

declare(strict_types=1);

namespace Capell\AgentBridge\Data;

use Illuminate\Database\Eloquent\Model;
use Spatie\LaravelData\Data;

/**
 * What a capability says it checks before it reads or changes anything.
 *
 * Every capability states one of these when it is registered. Agent Bridge refuses to run
 * a capability that states neither, for people and for tokens, so a check that was
 * forgotten shows up as a refusal instead of as somebody else's records.
 */
final class CapabilityAccessData extends Data
{
    /**
     * @param  class-string<Model>|null  $recordModel
     */
    private function __construct(
        public readonly ?string $recordModel = null,
        public readonly ?string $recordAbility = null,
    ) {}

    /**
     * The capability checks this ability on each record it reads or changes, in the record's
     * own site, and refuses or leaves out the records that fail it.
     *
     * @param  class-string<Model>  $recordModel
     */
    public static function eachRecord(string $recordModel, string $recordAbility): self
    {
        return new self($recordModel, $recordAbility);
    }

    /**
     * The capability touches no record that belongs to a site, so its policy ability is the
     * whole check. A capability that states this must name a policy ability.
     */
    public static function noRecords(): self
    {
        return new self;
    }

    public function checksRecords(): bool
    {
        return $this->recordModel !== null && $this->recordAbility !== null && $this->recordAbility !== '';
    }
}
