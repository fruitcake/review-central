<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\ActionRefused;
use App\Http\Controllers\Controller;
use App\Models\ReviewRun;
use App\Models\RunnerMachine;
use App\Runners\Local\LocalReviews;
use App\Runners\Local\SkillArchive;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a machine of the local runner asks this server: whether there is work, a
 * review to take, and where to leave its report.
 */
class RunnerController extends Controller
{
    public function __construct(protected LocalReviews $reviews) {}

    /**
     * Who the machine is here and how many reviews wait for it, without taking one.
     */
    public function status(Request $request): JsonResponse
    {
        $machine = $this->machine($request);

        return response()->json([
            'machine' => $machine->name,
            'tenant' => $machine->tenant->name,
            'waiting' => $this->reviews->waiting($machine),
            'skill' => SkillArchive::version(),
        ]);
    }

    public function claim(Request $request): JsonResponse|Response
    {
        $data = $request->validate([
            'reviewers' => ['nullable', 'array'],
            'reviewers.*' => ['string', Rule::in(array_column(LocalReviews::REVIEWERS, 'value'))],
        ]);

        $job = $this->reviews->claim($this->machine($request), $data['reviewers'] ?? []);

        return $job === null ? response()->noContent() : response()->json($job);
    }

    /**
     * The review's scripts, at the version a claimed review names.
     */
    public function skill(): BinaryFileResponse
    {
        return response()->download(SkillArchive::path(), 'skill.tar.gz', ['X-Skill-Version' => SkillArchive::version()]);
    }

    public function heartbeat(Request $request, ReviewRun $run): JsonResponse
    {
        $data = $request->validate(['output' => ['nullable', 'string']]);

        return $this->answer(fn (): array => $this->reviews->heartbeat($this->machine($request), $run, $data['output'] ?? null));
    }

    public function report(Request $request, ReviewRun $run): JsonResponse
    {
        $data = $request->validate([
            'commit' => ['required', 'string', 'regex:/^[0-9a-f]{40,64}$/'],
            'report' => ['required', 'array'],
            'usage' => ['nullable', 'array'],
            'seconds' => ['nullable', 'integer', 'min:0'],
            'output' => ['nullable', 'string'],
        ]);

        return $this->answer(fn (): array => $this->reviews->report($this->machine($request), $run, $data['commit'], $data['report'], $data['usage'] ?? [], $data['seconds'] ?? null, $data['output'] ?? null));
    }

    public function fail(Request $request, ReviewRun $run): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000'], 'output' => ['nullable', 'string']]);

        return $this->answer(function () use ($request, $run, $data): array {
            $this->reviews->fail($this->machine($request), $run, $data['reason'], $data['output'] ?? null);

            return ['failed' => true];
        });
    }

    /**
     * @param  callable(): array<string, mixed>  $do
     */
    protected function answer(callable $do): JsonResponse
    {
        try {
            return response()->json($do());
        } catch (ActionRefused $refused) {
            // Not this machine's review any more: it stops, and says nothing further.
            return response()->json(['message' => $refused->getMessage()], 409);
        }
    }

    protected function machine(Request $request): RunnerMachine
    {
        /** @var RunnerMachine $machine */
        $machine = $request->attributes->get('machine');

        return $machine;
    }
}
