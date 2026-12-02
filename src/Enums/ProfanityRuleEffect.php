<?php

namespace ApiMedia\LaravelProfanity\Enums;

enum ProfanityRuleEffect: string
{
    case Block = 'block';
    case Allow = 'allow';

    public function label(): string
    {
        return trans('profanity::effects.'.$this->value);
    }
}
