<?php

namespace App\Http\Controllers\Admin;

use App\Billing\Money;
use App\Enums\GenerationStatus;
use App\Http\Controllers\Controller;
use App\Models\Generation;
use App\Pixelforge\PixelforgeClient;
use App\Pixelforge\PixelforgeException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

class ReportController extends Controller
{
    /**
     * Credit spend, provider cost and profit per UTC day and per user,
     * next to what Pixelforge itself reports for the same days.
     */
    public function __invoke(Request $request, PixelforgeClient $pixelforge): Response
    {
        $validated = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);

        // Days are UTC days, and a generation counts on the day it completed:
        // the same rule Pixelforge uses for GET /v1/usage.
        $to = CarbonImmutable::parse($validated['to'] ?? now('UTC')->toDateString(), 'UTC');
        $from = CarbonImmutable::parse($validated['from'] ?? $to->subDays(6)->toDateString(), 'UTC');

        if ($from->diffInDays($to) > 91) {
            $from = $to->subDays(91);
        }

        $rows = Generation::query()
            ->where('status', GenerationStatus::Succeeded)
            ->whereBetween('completed_at', [$from->startOfDay(), $to->endOfDay()])
            ->selectRaw('DATE(completed_at) as day, user_id, COUNT(*) as generations, SUM(charge) as charged, SUM(provider_cost) as provider_cost')
            ->groupByRaw('DATE(completed_at), user_id')
            ->with('user:id,name,email')
            ->get();

        $reported = $this->reportedByPixelforge($pixelforge, $from, $to);

        $days = [];

        for ($day = $to; $day->gte($from); $day = $day->subDay()) {
            $date = $day->toDateString();
            $dayRows = $rows->where('day', $date)->sortByDesc('charged')->values();
            $providerCost = (int) $dayRows->sum('provider_cost');
            $reportedCost = $reported?->get($date);

            $days[] = [
                'date' => $date,
                ...$this->totals($dayRows),
                'reported_provider_cost' => $reportedCost === null ? null : Money::toDecimal($reportedCost),
                'matches_pixelforge' => $reportedCost === null ? null : $reportedCost === $providerCost,
                'users' => $dayRows->map(fn (Generation $row): array => [
                    'name' => $row->user->name,
                    'email' => $row->user->email,
                    ...$this->totals(collect([$row])),
                ])->all(),
            ];
        }

        return Inertia::render('admin/Report', [
            'filters' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'days' => $days,
            'totals' => $this->totals($rows),
            'pixelforge_available' => $reported !== null,
        ]);
    }

    /**
     * @param  Collection<int, Generation>  $rows
     * @return array{generations: int, charged: string, provider_cost: string, profit: string}
     */
    private function totals(Collection $rows): array
    {
        $charged = (int) $rows->sum('charged');
        $providerCost = (int) $rows->sum('provider_cost');

        return [
            'generations' => (int) $rows->sum('generations'),
            'charged' => Money::toDecimal($charged),
            'provider_cost' => Money::toDecimal($providerCost),
            'profit' => Money::toDecimal($charged - $providerCost),
        ];
    }

    /**
     * Pixelforge's own figure per day, in nanodollars, or null if it cannot be reached.
     * The report still renders without it; it just cannot show the comparison.
     *
     * @return Collection<string, int>|null
     */
    private function reportedByPixelforge(PixelforgeClient $pixelforge, CarbonImmutable $from, CarbonImmutable $to): ?Collection
    {
        try {
            $usage = $pixelforge->usage($from->toDateString(), $to->toDateString());
        } catch (PixelforgeException) {
            return null;
        }

        return collect($usage['data'] ?? [])
            ->mapWithKeys(fn (array $day): array => [$day['date'] => Money::fromDecimal($day['cost_usd'])]);
    }
}
