---
paths:
  - '**/*.php'
---

# Laravel

The stack's own rules come from the stack's own skills where the repository has them, and this guide does not restate them. Laravel Boost is a dev dependency, and the review installs none, so they are only there when the repository commits them (`.claude/skills/` or `.agents/skills/`). In a Claude review the repository's `.claude/skills/` is renamed to `.claude/skills.as-text/`, so it is read and not loaded. Then they are the authority on what good looks like here: read `laravel-best-practices/SKILL.md`, then open the rule files under `laravel-best-practices/rules/` that cover what the diff touches: `security.md` for authorisation, mass assignment, escaping, uploads and rate limiting; `db-performance.md` for query counts, eager loading and indexes; then `eloquent.md`, `queue-jobs.md`, `error-handling.md`, `scheduling.md`, `validation.md` or `migrations.md` as the change requires. Read `livewire-development` the same way when the diff touches Livewire.

## What the step gives you

`vendor/` is installed without the development packages when Composer could run: read a package's own code there before judging its API. There is no database and no `.env`.

## Where the wiring lives

A class nothing reaches reads as correct code. Check the other side of each of these:

- a listener or observer: `EventServiceProvider`, `#[ObservedBy]`, or event discovery in `bootstrap/app.php`;
- a scheduled command: `routes/console.php` or the console kernel;
- a route: `routes/*.php`, and the middleware group it lands in;
- a policy: the model-to-policy mapping or naming convention, and the `authorize`/`can` call that uses it;
- a queued job: the connection and queue it is dispatched to, and whether a worker listens there.

## Security

Laravel already stops the textbook cases: CSRF on web forms, SQL injection through Eloquent's bindings, escaping in `{{ }}`. What gets through is where code steps outside those defaults, or where the framework has no default at all. These are the places to look; what counts as a finding, what is excluded and what is this change's doing stay as the method says.

- **Ownership.** `auth` proves someone signed in, not that the record is theirs. An id, uuid or slug from the route, the body or a hidden field, loaded with `find`, `findOrFail` or implicit binding and then acted on, needs a policy, a load through the user's relation (`$request->user()->orders()->findOrFail($id)`) or `scopeBindings()`. A `FormRequest::authorize()` that returns `true` on a request that changes someone's data checks nothing.
- **Livewire.** Every public property can be set from the browser, with or without `wire:model`, and every public method can be called with any arguments, in any order. A property the server decides (an id, a price, an `isOwner` flag) needs `#[Locked]`. A property the view binds must be validated in the action instead. Authorisation in `mount()` runs once: each action that reads or changes someone's data checks again, on freshly loaded data. A model parameter on an action (`select(CartItem $item)`) binds any id.
- **Callbacks and webhooks.** A return URL's `?status=paid` is the payer's word: the paid state comes from the provider. `$request->bearerToken() !== config('x.token')` lets a request in when both are null, and `env()` outside `config/` is null once the config is cached, so this check fails open only in production. Look for a configured, non-empty secret compared with `hash_equals`, a signature over the body where the sender offers one, and idempotency against replays.
- **Signing in from data.** `Auth::login`/`loginUsingId` with an id from a query string, a payment or a webhook. A registration or "resend" endpoint that runs `firstOrCreate`/`updateOrCreate` on the email address and returns a token hands out the existing account. Socialite with `->stateless()` on a browser flow has no state to check. Signed links: `signed` middleware actually applied, an expiry, and a single use recorded only after the action succeeded.
- **Identity claimed, not proven.** A guest checkout, booking or import that resolves the customer by `User::where('email', $input)` and attaches the record to the account it finds puts a stranger's order, and their personal data, on that account. Every line is idiomatic; the rule is wrong.
- **Raw output.** `{!! !!}`, `new HtmlString`, `Str::markdown()` without `html_input => 'strip'` and `allow_unsafe_links => false`, on anything not built from constants. `{{ }}` does not make a value safe in a JavaScript context: in `<script>`, `x-data`, `x-init` or `wire:click` it needs `@js()`. A link from users or another system needs a scheme allowlist, because escaping does not stop `javascript:`. `redirect($request->input(...))` or `redirect()->away()` with a value someone else controls is an open redirect.
- **Raw SQL and mass assignment.** `whereRaw`, `orderByRaw`, `selectRaw`, `DB::raw` and `DB::statement` with interpolated values. `orderBy` and `where` with a column name from the request need an allowlist. `create($request->all())`, `fill($request->input())` or `forceFill` on a model whose `$fillable` or `$guarded = []` reaches `role`, `user_id`, `tenant_id`, a price or a status.
- **Paths and outbound requests.** `Storage::get/download/delete`, `response()->download()` or `File::delete()` on a path whose filename column a request can write. `storeAs($file->getClientOriginalName())`. `Http::get($url)` with a URL from a user or an upstream system.
- **Tenancy.** `exists:table,id` and `unique` rules, route model binding and `DB::table` look across tenants unless scoped. `withoutGlobalScopes`, queued jobs and console commands run without the tenant context a global scope relies on.
- **Ops tools and the edges.** A `viewTelescope`, `viewHorizon`, `viewPulse` or `canAccessPanel` gate that returns `true`, or lets everyone in outside one environment. `return $model` or `response()->json($model)` without a resource sends every column, including those added later. A throttle on login, password reset or a one-time code keyed on the IP alone is guessed from many addresses, and route throttles do not see a Livewire action.

## before_release

A new migration (`php artisan migrate`), a new `config()` or `env()` key, a changed queue connection, a new scheduled command, a new queue that needs a worker.
