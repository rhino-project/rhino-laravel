<?php

namespace Rhino\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Downloads the Rhino AI skill from the documentation site into a project.
 *
 * Everything is fetched and checked before anything is written, so a failed
 * download never leaves half a skill behind.
 */
class SkillInstaller
{
    public const URL = 'https://rhino-project.org/skills/rhino';

    /** Where each AI tool looks for project skills. */
    public const DESTINATIONS = [
        'claude' => '.claude/skills/rhino',
        'agents' => '.agents/skills/rhino',
    ];

    public function __construct(protected string $url = self::URL)
    {
    }

    /**
     * @param  array<int, string>  $tools  keys of DESTINATIONS
     * @return array<int, string>  the directories written, relative to $basePath
     */
    public function install(string $basePath, array $tools): array
    {
        $files = $this->download();
        $written = [];

        foreach ($tools as $tool) {
            $directory = self::DESTINATIONS[$tool]
                ?? throw new RuntimeException("Unknown AI tool: {$tool}");

            foreach ($files as $path => $content) {
                $target = "{$basePath}/{$directory}/{$path}";
                File::ensureDirectoryExists(dirname($target));
                File::put($target, $content);
            }

            $written[] = $directory;
        }

        return $written;
    }

    /** @return array<string, string>  relative path => content */
    protected function download(): array
    {
        $manifest = json_decode($this->get('manifest.json'), true);

        if (! is_array($manifest['files'] ?? null) || $manifest['files'] === []) {
            throw new RuntimeException('The skill file list is not valid.');
        }

        $files = [];

        foreach ($manifest['files'] as $file) {
            $path = is_string($file['path'] ?? null) ? $file['path'] : '';

            // Names come from the network: stay inside the skill directory.
            if (! preg_match('#\A[A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*\z#', $path)) {
                throw new RuntimeException("Unexpected file name in the skill: {$path}");
            }

            $content = $this->get($path);

            if (! hash_equals((string) ($file['sha256'] ?? ''), hash('sha256', $content))) {
                throw new RuntimeException("{$path} did not download correctly.");
            }

            $files[$path] = $content;
        }

        return $files;
    }

    protected function get(string $path): string
    {
        return Http::timeout(15)->get("{$this->url}/{$path}")->throw()->body();
    }
}
