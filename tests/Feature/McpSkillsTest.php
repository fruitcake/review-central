<?php

use App\Models\ReviewInstruction;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Laravel\Passport\Passport;
use Symfony\Component\Yaml\Yaml;

/**
 * Sends a request of the MCP revision the skills extension belongs to, with the
 * headers that revision asks for.
 *
 * @param  array<string, mixed>  $params
 */
function skillsRequest(string $method, array $params = []): TestResponse
{
    return test()
        ->withHeaders(array_filter([
            'MCP-Protocol-Version' => '2026-07-28',
            'Mcp-Method' => $method,
            'Mcp-Name' => $params['uri'] ?? null,
        ]))
        ->postJson('/mcp/agent', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => $method,
            'params' => [
                ...$params,
                '_meta' => [
                    'io.modelcontextprotocol/protocolVersion' => '2026-07-28',
                    'io.modelcontextprotocol/clientCapabilities' => (object) [],
                ],
            ],
        ]);
}

beforeEach(function () {
    Passport::actingAs(User::factory()->create(), ['mcp:use']);
});

it('declares the skills extension beside resources', function () {
    skillsRequest('server/discover')
        ->assertOk()
        ->assertJsonPath('result.capabilities.extensions', ['io.modelcontextprotocol/skills' => []])
        ->assertJsonStructure(['result' => ['capabilities' => ['resources']]]);
});

it('serves the Laravel security review as a skill whose files match the digests it lists', function () {
    $list = skillsRequest('skills/list')->assertOk();
    $skill = $list->json('result.skills.0');

    expect($list->json('result.skills'))->toHaveCount(1)
        ->and($list->json('result.resultType'))->toBe('complete')
        ->and($list->json('result.cacheScope'))->toBe('public')
        ->and($skill['uri'])->toBe('skill://laravel-security-review/SKILL.md')
        ->and(array_column($skill['resources'], 'uri'))->toBe([
            'skill://laravel-security-review/SKILL.md',
            'skill://laravel-security-review/references/security-prompt.md',
            'skill://laravel-security-review/references/stack-laravel.md',
        ]);

    foreach ($skill['resources'] as $file) {
        $read = skillsRequest('resources/read', ['uri' => $file['uri']])->assertOk();
        $text = $read->json('result.contents.0.text');

        expect('sha256:'.hash('sha256', $text))->toBe($file['digest'])
            ->and(strlen($text))->toBe($file['size'])
            ->and($read->json('result.contents.0.mimeType'))->toBe('text/markdown');
    }

    $skillFile = skillsRequest('resources/read', ['uri' => $skill['uri']])->json('result.contents.0.text');
    preg_match('/\A---\n(.*?)\n---\n/s', $skillFile, $frontmatter);

    expect(Yaml::parse($frontmatter[1]))->toBe($skill['frontmatter'])
        ->and($skill['frontmatter']['name'])->toBe('laravel-security-review');
});

it('serves the security review\'s method as the platform keeps it, and gives a skill by its address with the new digest', function () {
    ReviewInstruction::query()->create(['key' => 'security', 'title' => 'Security review', 'position' => 5, 'body' => 'Look for a missing tenant scope first.']);

    $get = skillsRequest('skills/get', ['uri' => 'skill://laravel-security-review/SKILL.md'])->assertOk();
    $method = collect($get->json('result.skill.resources'))->firstWhere('uri', 'skill://laravel-security-review/references/security-prompt.md');

    expect($method['digest'])->toBe('sha256:'.hash('sha256', 'Look for a missing tenant scope first.'));

    skillsRequest('resources/read', ['uri' => $method['uri']])
        ->assertJsonPath('result.contents.0.text', 'Look for a missing tenant scope first.');
});

it('refuses a skill address it does not serve', function () {
    skillsRequest('skills/get', ['uri' => 'skill://laravel-security-review/references/stack-laravel.md'])
        ->assertJsonPath('error.code', -32602);
});
