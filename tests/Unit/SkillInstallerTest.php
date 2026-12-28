<?php

namespace Rhino\Tests\Unit;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Rhino\Support\SkillInstaller;
use Rhino\Tests\TestCase;

class SkillInstallerTest extends TestCase
{
    protected string $project;

    protected function setUp(): void
    {
        parent::setUp();

        $this->project = sys_get_temp_dir() . '/rhino-skill-' . uniqid();
        File::ensureDirectoryExists($this->project);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->project);

        parent::tearDown();
    }

    protected function fakeSkill(array $files, array $served = []): void
    {
        $manifest = ['name' => 'rhino', 'files' => []];
        $responses = [];

        foreach ($files as $path => $content) {
            $manifest['files'][] = ['path' => $path, 'sha256' => hash('sha256', $content)];
            $responses[SkillInstaller::URL . '/' . $path] = Http::response($served[$path] ?? $content);
        }

        Http::fake([SkillInstaller::URL . '/manifest.json' => Http::response($manifest)] + $responses + ['*' => Http::response('', 404)]);
    }

    public function test_it_writes_every_file_for_each_tool(): void
    {
        $this->fakeSkill(['SKILL.md' => '# Rhino', 'references/server.md' => 'rules']);

        $written = (new SkillInstaller())->install($this->project, ['claude', 'agents']);

        $this->assertSame(['.claude/skills/rhino', '.agents/skills/rhino'], $written);

        foreach ($written as $directory) {
            $this->assertSame('# Rhino', File::get("{$this->project}/{$directory}/SKILL.md"));
            $this->assertSame('rules', File::get("{$this->project}/{$directory}/references/server.md"));
        }

        Http::assertSentCount(3);
    }

    public function test_it_replaces_an_older_copy(): void
    {
        File::ensureDirectoryExists("{$this->project}/.claude/skills/rhino");
        File::put("{$this->project}/.claude/skills/rhino/SKILL.md", 'old');
        $this->fakeSkill(['SKILL.md' => 'new']);

        (new SkillInstaller())->install($this->project, ['claude']);

        $this->assertSame('new', File::get("{$this->project}/.claude/skills/rhino/SKILL.md"));
    }

    public function test_a_damaged_download_writes_nothing(): void
    {
        $this->fakeSkill(['SKILL.md' => '# Rhino', 'references/server.md' => 'rules'], ['references/server.md' => 'rul']);

        $this->assertInstallFails('did not download correctly');
    }

    public function test_an_unreachable_site_writes_nothing(): void
    {
        Http::fake(['*' => Http::response('', 503)]);

        $this->assertInstallFails('503');
    }

    #[DataProvider('unsafePaths')]
    public function test_it_refuses_paths_outside_the_skill(string $path): void
    {
        $this->fakeSkill([$path => 'x']);

        $this->assertInstallFails('Unexpected file name');
    }

    public static function unsafePaths(): array
    {
        return [['../evil.md'], ['references/../../evil.md'], ['/etc/evil'], ['.env'], ['a\\..\\evil'], [''], ["ok.md\n"]];
    }

    public function test_it_refuses_an_empty_file_list(): void
    {
        $this->fakeSkill([]);

        $this->assertInstallFails('not valid');
    }

    protected function assertInstallFails(string $message): void
    {
        try {
            (new SkillInstaller())->install($this->project, ['claude']);
            $this->fail('Expected the installation to fail.');
        } catch (\PHPUnit\Framework\AssertionFailedError $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist("{$this->project}/.claude");
    }
}
