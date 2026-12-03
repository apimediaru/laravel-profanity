<?php

namespace ApiMedia\LaravelProfanity;

use ApiMedia\Profanity\Contracts\ExplainsProfanity;
use ApiMedia\Profanity\Exceptions\ProfanityException;
use ApiMedia\Profanity\Exceptions\ProfanityMatchFailed;
use ApiMedia\Profanity\ProfanityPcreEvent;
use ApiMedia\Profanity\ProfanityReport;

/** @internal */
final class ExplainingPassOnMatchError extends PassOnMatchError implements ExplainsProfanity
{
    public function explain(string $text): ProfanityReport
    {
        assert($this->filter instanceof ExplainsProfanity);
        try {
            return $this->filter->explain($text);
        } catch (ProfanityException $error) {
            $this->reporter->reportMatchError($error, $this->model);
            $events = $error instanceof ProfanityMatchFailed
                ? [new ProfanityPcreEvent(null, $error->token ?? $text, $error->dictionaryKey, $error->pcreCode, $error->reason, false)]
                : [];

            return new ProfanityReport($text, $text, [], [], [], $events);
        }
    }
}
