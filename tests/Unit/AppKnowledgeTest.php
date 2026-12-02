<?php

declare(strict_types=1);

namespace PigMobileUse\Test\Android;

use PHPUnit\Framework\TestCase;
use Pig\CodingAgent\Prompt\Skills;
use Pig\CodingAgent\Utils\Yaml;

/**
 * The app task guides are discovered by the single mobile-use skill, not as separate skills.
 * Each guide identifies the relevant packages and, when known, verified iOS bundle IDs.
 */
final class AppKnowledgeTest extends TestCase
{
    private const string SKILLS = __DIR__ . '/../../skills';

    public function testEachSkillFolderIsOneSkillAndTheAppNotesAreNotSkills(): void
    {
        [$skills, $warnings] = Skills::fromDirectories([self::SKILLS]);

        $this->assertSame([], $warnings);
        $this->assertSame(
            ['mobile-use'],
            array_map(static fn ($s): string => $s->name, $skills),
        );
    }

    /** `messaging.md` is a note the skill points to, beside the app notes, not a skill. */
    public function testTheMessagingNoteIsWhereTheSkillSaysItIs(): void
    {
        $this->assertFileExists(self::SKILLS . '/mobile-use/messaging.md');
        $this->assertStringContainsString('`messaging.md`', (string) file_get_contents(self::SKILLS . '/mobile-use/SKILL.md'));
    }

    /** A skill's description is in every request's system prompt, so it stays short. */
    public function testEverySkillsDescriptionIsShort(): void
    {
        [$skills] = Skills::fromDirectories([self::SKILLS]);

        foreach ($skills as $skill) {
            $this->assertLessThanOrEqual(250, mb_strlen($skill->description), $skill->name);
        }
    }

    public function testPokemonGuideExposesFastBattleReference(): void
    {
        self::assertSame('jp.pokemon.pokemontcgp', \PigMobileUse\AppCatalog::androidPackage('Pokemen Pocket'));
        $guide = \PigMobileUse\AppCatalog::guideFor('android', 'jp.pokemon.pokemontcgp');
        self::assertNotNull($guide);
        self::assertFileExists($guide['path']);
        self::assertFileExists($guide['battle']);
        self::assertStringContainsString('battle.md', (string) file_get_contents($guide['path']));
        $battle = (string) file_get_contents($guide['battle']);
        self::assertStringContainsString('mobile_game(mode="wait"', $battle);
        self::assertStringContainsString('mobile_game(mode="choose"', $battle);
        self::assertStringContainsString('Do not write a codemode loop', $battle);
        self::assertNull(\PigMobileUse\AppCatalog::guideFor('android', 'com.example.unknown'));
    }

    public function testEveryAppNoteNamesItsAppAndPackages(): void
    {
        $notes = glob(self::SKILLS . '/mobile-use/apps/*/APP.md') ?: [];
        $this->assertCount(24, $notes);
        $iosIds = array_column(\PigMobileUse\Ios\Apps::catalog(), 'bundle_id');
        $iosIds[] = 'com.apple.Preferences';

        foreach ($notes as $note) {
            $content = (string) file_get_contents($note);
            $this->assertSame(1, preg_match('/\A---\n(.*?)\n---\n/s', $content, $m), "{$note} has frontmatter");

            $front = Yaml::parse($m[1]);
            $this->assertIsArray($front, $note);
            $this->assertSame(basename(dirname($note)), $front['name'] ?? null, "{$note} is named after its folder");
            $this->assertIsArray($front['packages'] ?? null, "{$note} lists its packages");
            foreach ($front['ios_bundle_ids'] ?? [] as $bundle) {
                $this->assertContains($bundle, $iosIds, "{$note} uses a checked iOS bundle ID");
            }
        }
    }
}
