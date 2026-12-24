<?php

declare(strict_types=1);

namespace App\Mcp\Skills;

/**
 * The agent skills the agent's MCP server serves, by the MCP skills extension:
 * each skill as `skill://<name>/SKILL.md` with its files beside it, every file
 * listed with the digest and size of its bytes, which a client checks before it
 * uses the file. The files themselves are read as resources.
 */
class SkillCatalog
{
    public const EXTENSION = 'io.modelcontextprotocol/skills';

    /**
     * How long a client may use a listing or a file before asking again. The texts
     * change when an administrator edits them, and five minutes later every client
     * has the change.
     */
    public const TTL_MS = 300_000;

    public function __construct(protected SecurityReviewSkill $securityReview) {}

    /**
     * The entry of each skill, as skills/list and skills/get give it.
     *
     * @return list<array{uri: string, frontmatter: array<string, string>, resources: list<array{uri: string, digest: string, size: int}>}>
     */
    public function entries(): array
    {
        return [$this->entry($this->securityReview)];
    }

    /**
     * The entry of the skill whose SKILL.md this is, or null.
     *
     * @return array{uri: string, frontmatter: array<string, string>, resources: list<array{uri: string, digest: string, size: int}>}|null
     */
    public function find(string $uri): ?array
    {
        return collect($this->entries())->firstWhere('uri', $uri);
    }

    /**
     * Every file of every skill, to read as a resource.
     *
     * @return list<SkillFile>
     */
    public function resources(): array
    {
        $files = $this->securityReview->files();

        return array_map(fn (string $path, string $text): SkillFile => new SkillFile($this->uri($this->securityReview, $path), $text), array_keys($files), $files);
    }

    /**
     * @return array{uri: string, frontmatter: array<string, string>, resources: list<array{uri: string, digest: string, size: int}>}
     */
    protected function entry(SecurityReviewSkill $skill): array
    {
        $files = $skill->files();

        return [
            'uri' => $this->uri($skill, 'SKILL.md'),
            'frontmatter' => $skill->frontmatter(),
            'resources' => array_map(fn (string $path, string $text): array => [
                'uri' => $this->uri($skill, $path),
                'digest' => 'sha256:'.hash('sha256', $text),
                'size' => strlen($text),
            ], array_keys($files), $files),
        ];
    }

    protected function uri(SecurityReviewSkill $skill, string $path): string
    {
        return 'skill://'.$skill::NAME.'/'.$path;
    }
}
