<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A classified pull request ran at a start effort and model tier, a normal one a
 * step up and a complex one two. Now a simple or normal one runs at one effort and
 * model and a complex one at its own: what was set becomes what a normal and a
 * complex one ran at, so neither changes.
 */
return new class extends Migration
{
    private const EFFORTS = ['low', 'medium', 'high', 'xhigh'];

    private const TIERS = ['cheapest', 'default', 'smartest'];

    public function up(): void
    {
        Schema::table('review_settings', function (Blueprint $table) {
            $table->string('strategy_complex_effort', 16)->nullable();
            $table->string('strategy_complex_model', 16)->nullable();
        });

        DB::table('review_settings')
            ->where(fn ($query) => $query->whereNotNull('strategy_effort')->orWhereNotNull('strategy_model'))
            ->orderBy('id')
            ->each(function (object $setting): void {
                DB::table('review_settings')->where('id', $setting->id)->update([
                    'strategy_effort' => self::step(self::EFFORTS, $setting->strategy_effort, 1),
                    'strategy_complex_effort' => self::step(self::EFFORTS, $setting->strategy_effort, 2),
                    'strategy_model' => self::step(self::TIERS, $setting->strategy_model, 1),
                    'strategy_complex_model' => self::step(self::TIERS, $setting->strategy_model, 2),
                ]);
            });
    }

    public function down(): void
    {
        DB::table('review_settings')
            ->where(fn ($query) => $query->whereNotNull('strategy_effort')->orWhereNotNull('strategy_model'))
            ->orderBy('id')
            ->each(function (object $setting): void {
                DB::table('review_settings')->where('id', $setting->id)->update([
                    'strategy_effort' => self::step(self::EFFORTS, $setting->strategy_effort, -1),
                    'strategy_model' => self::step(self::TIERS, $setting->strategy_model, -1),
                ]);
            });

        Schema::table('review_settings', function (Blueprint $table) {
            $table->dropColumn(['strategy_complex_effort', 'strategy_complex_model']);
        });
    }

    /**
     * The value so many steps along, within the ends; one that is not on the scale,
     * such as each reviewer's own model, or none, stays as it is.
     *
     * @param  array<int, string>  $scale
     */
    private static function step(array $scale, ?string $value, int $steps): ?string
    {
        $at = array_search($value, $scale, true);

        return $at === false ? $value : $scale[max(0, min(count($scale) - 1, $at + $steps))];
    }
};
