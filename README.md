# Pixelforge Studio

My take-home for the Senior Product Engineer role at PromptEdit: a Laravel + Vue + Inertia app where users generate images through the Pixelforge API and are charged exactly what each image cost, plus a 25% markup.

Both stretch goals are included: the admin report and credit balances.

**Live:** https://pixelforge-studio-hmnb.onrender.com

## What it does

- **Generate.** Write a prompt, pick a size and quality, add up to four reference image URLs. The price is shown before you submit: the expected price and the most it can cost.
- **History.** Every generation with live status (waiting for a slot, queued, generating, done, failed), the estimate, the exact amount charged, and the image.
- **Balances.** Each user has a credit balance in US dollars. "Buy credits" adds credits without taking a payment. You cannot start a generation you might not be able to afford.
- **Admin report.** Credit spend, provider cost and profit per UTC day and per user, with Pixelforge's own figure from `GET /v1/usage` beside it and a tick when the two match to the nanodollar.

## How the money is kept exact

This is the part I spent the most care on, so here is the reasoning.

**Everything is whole nanodollars.** Pixelforge publishes costs with nine decimal places and a token at $1.00 per 1M costs exactly 1,000 nanodollars. So every amount in the app is an integer number of nanodollars (`App\Billing\Money`), stored in `BIGINT` columns. There is no float anywhere in the billing path, in PHP or in the browser. The server sends money to the frontend as exact decimal strings and the frontend only formats them.

**Rates are never rounded.** A quoted rate like `"12.50"` converts to a whole number of nanodollars per token. If Pixelforge ever published a rate finer than that, `Rates::fromQuoted()` throws instead of rounding. I would rather a generation fail loudly than have the books drift from the provider's.

**The 25% markup rounds up.** Cost × 1.25 can land on a fraction of a nanodollar. I round that up, so the charge is never below cost plus markup. The most this adds is one nanodollar per generation. I chose not to round to cents: the costs are fractions of a cent, and rounding each charge up to a cent would turn a $0.014 image into a $0.02 one, and rounding down would give the margin away.

**A generation is billed at its own rates.** Pixelforge fixes the rates when a generation is created and returns them on the object. The charge is calculated from those, not from today's `/v1/pricing`.

**The estimate.** Output and reference-image tokens are exact. Text tokens are `ceil(characters / 4)` within ±15%, and reasoning tokens fall in a published range per quality. "Estimated" uses the text estimate and the middle of the reasoning range. "At most" uses +15% and the top of the range. There is a test that the documented worst case never exceeds this maximum.

**Balances use a hold, not a guess.** When you submit, the *maximum* price is reserved. When the generation finishes, you are charged the *actual* price and the reservation ends. If it fails, the reservation ends and you pay nothing. The balance itself is never stored: it is the sum of the ledger entries, so it cannot disagree with its own history.

## How it stays correct when Pixelforge misbehaves

**One place changes status and records money.** Pixelforge's view of a generation reaches the app three ways: the response to the create request, webhooks, and polling. All three call `GenerationRecorder::sync()`. It locks the generation row, moves the status forward only (queued → processing → succeeded/failed, never back, and never out of a final state), and writes the charge in the same transaction as the move to "succeeded". Because of that, order and repetition do not matter: any sequence of events ends in the same state.

**A charge cannot be recorded twice.** Three layers, each enough on its own:

1. Each webhook event id is stored under a unique index. A redelivered event hits the index and is acknowledged without being applied.
2. A resent event with a *new* id still does nothing, because the generation is already in a final state.
3. The ledger has a unique index on `(generation_id, type)`, so the database itself refuses a second charge.

**Webhooks.** The signature is verified against the raw body in constant time, and timestamps older than five minutes are rejected. The route lives outside the `web` middleware group. Storing the event and applying it happen in one transaction, so if applying fails the event is not marked as seen and Pixelforge's retry gets a clean second attempt.

**A webhook can arrive before the create request returns.** The generation is saved locally first, and its id is sent to Pixelforge as `metadata.local_id` (and as the `Idempotency-Key`). Webhooks are matched on that id, so an early webhook finds its row even though we do not know Pixelforge's id yet.

**Submitting is a queued job.** `SubmitGeneration` sends the request with the generation's id as the `Idempotency-Key`, so a retry after a timeout or a lost response cannot create or bill a second generation. On `429` and `503` it waits at least `Retry-After`, a little longer on each attempt, and gives up after ten minutes. A rejected prompt or any other permanent error fails the generation immediately, for free, with a message the user can act on.

**Webhooks are not guaranteed, so polling is the safety net.** After a successful submit, `PollGeneration` checks the generation with growing gaps until it is final. Usually a webhook has already finished the job and the poll does nothing.

## Decisions I made where the brief was open

- **One page for generating and history.** A new generation appears right under the form that created it, and you watch it complete.
- **Live status is polling, not websockets.** While anything is running, the page re-fetches just the list and the wallet every two seconds, and stops when everything is final. It needs no extra infrastructure and it is easy to reason about. With many concurrent users I would move to Reverb.
- **The estimate is calculated on the server.** The form asks the server for the price (debounced) instead of duplicating the formula in TypeScript. One implementation prices the estimate and the charge, so they cannot disagree.
- **New accounts get $1.00 of credit**, so the app can be tried without clicking "Buy credits" first.
- **Images are not copied to our own storage.** The brief says it is fine for images to stop loading once Pixelforge's URLs expire. The card shows a placeholder when that happens. In production I would download each image to S3 on success.
- **A day in the report is a UTC day, by completion time.** That is Pixelforge's rule for `/v1/usage`, and using the same one is what makes the two columns comparable.

## Running it locally

Requires PHP 8.4+, Composer and Node 22+.

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
touch database/database.sqlite
```

Create an API key in the Pixelforge dashboard and put it in `.env` together with its signing secret, and choose a password for the admin account:

```dotenv
PIXELFORGE_API_KEY=...
PIXELFORGE_WEBHOOK_SECRET=whsec_...
ADMIN_PASSWORD=...
```

```bash
php artisan migrate --seed
composer run dev          # web server, queue worker and Vite together
```

The queue worker is required: generations are submitted and polled on the queue.

For webhooks to reach your machine, expose it with a tunnel (Expose, ngrok, Cloudflare Tunnel) and set the key's webhook URL to `https://<your-tunnel>/webhooks/pixelforge`. Without a tunnel everything still works, only slower: polling picks up the results.

## Deployment

The deployed copy runs on Render's free tier from `render.yaml`: one Docker container and a Postgres database. The free tier gives a single process, so `docker/start.sh` runs the migrations, starts a queue worker in the background and then serves the app with FrankenPHP. On a paid host I would run the worker as its own process.

Free instances sleep after 15 minutes without traffic, so `.github/workflows/keepalive.yml` requests the health endpoint every ten minutes.

To deploy your own copy: create a Blueprint on Render from this repository, enter the Pixelforge API key and signing secret when asked, and set that key's webhook URL to `https://<your-app>.onrender.com/webhooks/pixelforge`.

## Tests

```bash
php artisan test
```

80 tests. The ones worth reading first:

- `tests/Feature/Billing/CostCalculatorTest.php`: the worked examples from the Pixelforge docs, to the nanodollar.
- `tests/Feature/Generations/WebhookTest.php`: duplicates, resends, out-of-order events, early webhooks, bad and replayed signatures.
- `tests/Feature/Generations/SubmitGenerationTest.php`: idempotency key, retries with `Retry-After`, permanent failures, polling.
- `tests/Feature/Admin/ReportTest.php`: totals per day and user, and the comparison with Pixelforge's usage.

## Reviewing the deployed app

- Register a normal account to generate images. It starts with $1.00; "Buy credits" in the top right adds more.
- The admin report is at `/admin/report`. The admin login is in the application form.
- Useful prompts: `[fail]`, `[slow]`, `[duplicate]`, `[blocked]`, `[overloaded]`.

## What I would do next

- Download images to our own storage so history outlives Pixelforge's 24-hour URLs.
- A scheduled reconciliation job that compares each day with `/v1/usage` and alerts on a mismatch, instead of showing it only when someone opens the report.
- A local limit on concurrent submissions, so the app queues its own work instead of learning about the limit of three from `429` responses.
- Push status updates over websockets once there are enough users for polling to matter.

## Where things are

| | |
|---|---|
| Money and pricing | `app/Billing/` |
| Status changes and charging | `app/Generations/GenerationRecorder.php` |
| Pixelforge client | `app/Pixelforge/` |
| Queue jobs | `app/Jobs/` |
| Webhook endpoint | `app/Http/Controllers/PixelforgeWebhookController.php` |
| Pages | `resources/js/pages/generations/Index.vue`, `resources/js/pages/admin/Report.vue` |
