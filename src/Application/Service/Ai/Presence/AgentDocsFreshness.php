<?php

declare(strict_types=1);

namespace Semitexa\Dev\Application\Service\Ai\Presence;

use Composer\InstalledVersions;

/**
 * Whether the project's AGENTS.md is the manual the installed framework ships.
 *
 * Until 2026-10-17 nothing updated it: `init --only-docs` writes AGENTS.md only
 * when it is missing, so every project kept the manual it was installed with.
 * The portal's was five months old and had no "Say you are here" directive, so
 * its agents never joined and nobody saw them. `bin/semitexa update` now
 * carries the agent docs; this says when a project has not taken them, by
 * hashing AGENTS.md against the scaffold manifest that ships them:
 * semitexa/installer's from step 7b of one source for bin/semitexa,
 * semitexa/update's before. Update's went in 7c, and reading it alone would
 * have made every answer UNKNOWN (Fable's review of update#132).
 */
final class AgentDocsFreshness
{
    public const CURRENT = 'current';
    /** A released version, not the newest: `bin/semitexa update` replaces it. */
    public const BEHIND = 'behind';
    /** No released version: edited here, so update leaves AGENTS.md.new to merge. */
    public const EDITED = 'edited';
    public const MISSING = 'missing';
    /** No manifest that ships AGENTS.md (neither package installed): nothing to say. */
    public const UNKNOWN = 'unknown';

    private const MANIFEST = 'resources/scaffold-manifest.json';

    public function __construct(private readonly string $projectRoot, private readonly ?string $manifestPath = null)
    {
    }

    public function agentsMd(): string
    {
        $file = $this->projectRoot . '/AGENTS.md';
        if (!is_file($file)) {
            return self::MISSING;
        }
        $entry = $this->entry('AGENTS.md');
        if ($entry === null) {
            return self::UNKNOWN;
        }
        $hash = (string) hash_file('sha256', $file);

        return match (true) {
            $hash === ($entry['current_sha256'] ?? null) => self::CURRENT,
            in_array($hash, (array) ($entry['previous_sha256'] ?? []), true) => self::BEHIND,
            default => self::EDITED,
        };
    }

    /**
     * The entry of the first manifest that ships $path: the installer's when
     * it carries the agent docs, update's in a project on an older release,
     * whose installer manifest has the runtime files only.
     *
     * @return array<string, mixed>|null
     */
    private function entry(string $path): ?array
    {
        foreach ($this->manifestPath !== null ? [$this->manifestPath] : $this->manifests() as $manifest) {
            if (!is_file($manifest)) {
                continue;
            }
            $data = json_decode((string) file_get_contents($manifest), true);
            foreach (is_array($data) ? (array) ($data['files'] ?? []) : [] as $entry) {
                if (is_array($entry) && ($entry['path'] ?? null) === $path) {
                    return $entry;
                }
            }
        }

        return null;
    }

    /**
     * The project's own copies first, then where Composer says the packages
     * are; the installer before update in each.
     *
     * @return list<string>
     */
    private function manifests(): array
    {
        $candidates = [];
        foreach (['semitexa/installer' => 'semitexa-installer', 'semitexa/update' => 'semitexa-update'] as $package => $dir) {
            $candidates[] = $this->projectRoot . '/vendor/' . $package . '/' . self::MANIFEST;
            $candidates[] = $this->projectRoot . '/packages/' . $dir . '/' . self::MANIFEST;
        }
        if (class_exists(InstalledVersions::class)) {
            foreach (['semitexa/installer', 'semitexa/update'] as $package) {
                $installed = InstalledVersions::isInstalled($package) ? InstalledVersions::getInstallPath($package) : null;
                if ($installed !== null) {
                    $candidates[] = $installed . '/' . self::MANIFEST;
                }
            }
        }

        return array_values(array_unique($candidates));
    }
}
