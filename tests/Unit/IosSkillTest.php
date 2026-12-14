<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Ios;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Prompt\Skills;

final class IosSkillTest extends TestCase
{
    /** One skill, and its description stays short: it is in every request's system prompt. */
    public function testThePackageHasOneSkillWithAShortDescription(): void
    {
        [$skills, $warnings] = Skills::fromPaths([dirname(__DIR__, 2) . '/skills'], __DIR__);

        $this->assertSame([], $warnings);
        $this->assertSame(['mobile-use'], array_map(static fn ($s): string => $s->name, $skills));
        $this->assertLessThanOrEqual(250, mb_strlen($skills[0]->description));
    }
}
