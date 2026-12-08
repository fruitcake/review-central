<?php

namespace Database\Factories;

use App\Models\PullRequestImage;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<PullRequestImage>
 */
class PullRequestImageFactory extends Factory
{
    public function definition(): array
    {
        return [
            'key' => Str::lower(Str::random(40)),
            'tenant_id' => Tenant::factory(),
            'user_id' => User::factory(),
            'repository' => 'acme/shop',
            'name' => 'screenshot.png',
            'disk' => 'local',
            'path' => fn (array $attributes): string => PullRequestImage::FOLDER."/{$attributes['tenant_id']}/{$attributes['key']}.png",
            'mime_type' => 'image/png',
            'size' => 100,
        ];
    }
}
