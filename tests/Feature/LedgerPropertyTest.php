<?php

namespace Tests\Feature;

use App\Models\GroceryShare;
use App\Models\GroceryWeek;
use App\Models\Payment;
use App\Models\Sister;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Generated-input check of the money ledger, driven through the real dashboard component.
 *
 * Property: after any sequence of sister, week and payment actions, every sister's balance
 * (Sister::outstandingTotal(), shown on the dashboard, in the email and in the SMS) equals, to the cent,
 * floor(total / 3) whole dollars for each week she was on the list when it was added (at the week's current total)
 * minus her payments, and an export followed by an import keeps every balance.
 *
 * The oracle below keeps the ledger in integer cents, independent of the app's floats and SQL sums.
 * Run one seed: LEDGER_SEED=17 php artisan test --compact tests/Feature/LedgerPropertyTest.php
 * Run more seeds: LEDGER_RUNS=200 php artisan test --compact tests/Feature/LedgerPropertyTest.php
 */
class LedgerPropertyTest extends TestCase
{
    use RefreshDatabase;

    private const STEPS_PER_RUN = 25;

    /** @var array<int, array{phone: ?string}> */
    private array $sisters = [];

    /** @var array<int, array{total_cents: int, charged: list<int>}> */
    private array $weeks = [];

    /** @var array<int, array{sister_id: int, cents: int}> */
    private array $payments = [];

    /** @var list<array{phone: string, message: string}> */
    private array $sentSms = [];

    /** @var list<string> */
    private array $log = [];

    private int $nextPhone = 1;

    /**
     * @return array<string, array{int}>
     */
    public static function seeds(): array
    {
        if ($seed = getenv('LEDGER_SEED')) {
            return ["seed {$seed}" => [(int) $seed]];
        }

        $runs = (int) (getenv('LEDGER_RUNS') ?: 30);

        return collect(range(1, $runs))->mapWithKeys(fn (int $seed): array => ["seed {$seed}" => [$seed]])->all();
    }

    #[DataProvider('seeds')]
    public function test_balances_match_the_cent_exact_ledger_after_any_action_sequence(int $seed): void
    {
        mt_srand($seed);
        Mail::fake();
        $this->mock(TwilioService::class)->shouldReceive('sendSms')->andReturnUsing(function (string $phone, string $message): void {
            $this->sentSms[] = ['phone' => $phone, 'message' => $message];
        });

        $component = Livewire::test('dashboard');

        for ($step = 1; $step <= self::STEPS_PER_RUN; $step++) {
            $this->takeRandomAction($component);
            $this->assertLedgerMatches("seed {$seed}, after step {$step}");
        }

        $this->exportWipeAndImport();
        $this->assertLedgerMatches("seed {$seed}, after export and import");
    }

    private function takeRandomAction(Testable $component): void
    {
        $roll = mt_rand(1, 100);

        match (true) {
            $roll <= 15 || count($this->sisters) < 2 && $roll <= 60 => $this->addSister($component),
            $roll <= 20 && $this->sisters !== [] => $this->deleteSister($component),
            $roll <= 50 => $this->addWeek($component),
            $roll <= 62 && $this->weeks !== [] => $this->updateWeek($component),
            $roll <= 90 && $this->sisters !== [] => $this->recordPayment($component),
            $this->payments !== [] => $this->deletePayment($component),
            default => $this->addWeek($component),
        };
    }

    private function addSister(Testable $component): void
    {
        $phone = mt_rand(0, 1) ? '555-01'.str_pad((string) $this->nextPhone++, 2, '0', STR_PAD_LEFT) : null;

        $component->call('cancelSisterForm')
            ->set('sisterName', 'Sister '.(count($this->sisters) + 1))
            ->set('sisterEmail', 'sister'.mt_rand().'@example.com')
            ->set('sisterPhone', $phone ?? '')
            ->call('saveSister')
            ->assertHasNoErrors();

        $id = (int) Sister::max('id');
        $this->sisters[$id] = ['phone' => $phone];
        $this->log[] = "add sister {$id}".($phone ? " with phone {$phone}" : '');
    }

    private function deleteSister(Testable $component): void
    {
        $id = $this->pick(array_keys($this->sisters));
        $component->call('deleteSister', $id);

        unset($this->sisters[$id]);
        $this->payments = array_filter($this->payments, fn (array $payment): bool => $payment['sister_id'] !== $id);
        foreach ($this->weeks as $weekId => $week) {
            $this->weeks[$weekId]['charged'] = array_values(array_diff($week['charged'], [$id]));
        }
        $this->log[] = "delete sister {$id}";
    }

    private function addWeek(Testable $component): void
    {
        $totalCents = $this->randomTotalCents();
        $this->sentSms = [];

        $component->set('totalAmount', $this->dollars($totalCents))
            ->set('weekDate', '2026-0'.mt_rand(1, 9).'-0'.mt_rand(1, 9))
            ->call('addWeek');

        $this->log[] = 'add week of '.$this->dollars($totalCents).' with '.count($this->sisters).' sisters';

        if (count($this->sisters) < 2) {
            $this->assertSame(count($this->weeks), GroceryWeek::count(), 'A week was added with fewer than 2 sisters. '.$this->history());

            return;
        }

        $id = (int) GroceryWeek::max('id');
        $this->weeks[$id] = ['total_cents' => $totalCents, 'charged' => array_keys($this->sisters)];

        foreach ($this->sisters as $sisterId => $sister) {
            if ($sister['phone'] === null) {
                continue;
            }

            $texts = array_values(array_filter($this->sentSms, fn (array $sms): bool => $sms['phone'] === $sister['phone']));
            $this->assertCount(1, $texts, "Sister {$sisterId} should get exactly one text. ".$this->history());
            $balance = $this->expectedBalanceCents($sisterId);
            $expectedText = $balance > 0
                ? 'Your current total balance is $'.number_format($balance / 100, 2).'.'
                : 'You still have $'.number_format(abs($balance) / 100, 2).' in credit';
            $this->assertStringContainsString($expectedText, $texts[0]['message'], "Wrong balance texted to sister {$sisterId}. ".$this->history());
        }
    }

    private function updateWeek(Testable $component): void
    {
        $id = $this->pick(array_keys($this->weeks));
        $totalCents = $this->randomTotalCents();

        $component->call('openEditWeek', $id)
            ->set('editTotalAmount', $this->dollars($totalCents))
            ->call('updateWeek')
            ->assertHasNoErrors();

        $this->weeks[$id]['total_cents'] = $totalCents;
        $this->log[] = "edit week {$id} to ".$this->dollars($totalCents);
    }

    private function recordPayment(Testable $component): void
    {
        $sisterId = $this->pick(array_keys($this->sisters));
        $cents = mt_rand(0, 3) === 0 ? mt_rand(1, 99) : mt_rand(1, 20_000_00);

        $component->call('openPaymentForm', $sisterId)
            ->set('paymentAmount', $this->dollars($cents))
            ->call('recordPayment')
            ->assertHasNoErrors();

        $id = (int) Payment::max('id');
        $this->payments[$id] = ['sister_id' => $sisterId, 'cents' => $cents];
        $this->log[] = "sister {$sisterId} pays ".$this->dollars($cents)." (payment {$id})";
    }

    private function deletePayment(Testable $component): void
    {
        $id = $this->pick(array_keys($this->payments));
        $component->call('deletePayment', $id);

        unset($this->payments[$id]);
        $this->log[] = "delete payment {$id}";
    }

    private function exportWipeAndImport(): void
    {
        $directory = storage_path('framework/testing/ledger-'.uniqid());

        try {
            $this->assertSame(0, Artisan::call('app:export-data', ['--path' => $directory]));
            $file = File::glob($directory.'/*.json')[0];

            foreach (['payments', 'grocery_shares', 'grocery_weeks', 'sisters'] as $table) {
                DB::table($table)->delete();
            }

            $this->assertSame(0, Artisan::call('app:import-data', ['file' => $file]), Artisan::output());
            $this->log[] = 'export, wipe, import';
        } finally {
            File::deleteDirectory($directory);
        }
    }

    private function assertLedgerMatches(string $where): void
    {
        $this->assertEqualsCanonicalizing(array_keys($this->sisters), Sister::pluck('id')->all(), "Sisters differ, {$where}. ".$this->history());

        foreach (array_keys($this->sisters) as $sisterId) {
            $this->assertSame(
                round($this->expectedBalanceCents($sisterId) / 100, 2),
                Sister::findOrFail($sisterId)->outstandingTotal(),
                "Balance of sister {$sisterId} is wrong, {$where}. ".$this->history(),
            );
        }

        foreach ($this->weeks as $weekId => $week) {
            $shareDollars = intdiv($week['total_cents'], 300);
            $this->assertEquals($shareDollars, GroceryWeek::findOrFail($weekId)->share_amount, "Week {$weekId} share_amount is wrong, {$where}. ".$this->history());

            $shares = GroceryShare::where('grocery_week_id', $weekId)->get();
            $this->assertEqualsCanonicalizing($week['charged'], $shares->pluck('sister_id')->all(), "Week {$weekId} charges the wrong sisters, {$where}. ".$this->history());
            foreach ($shares as $share) {
                $this->assertEquals($shareDollars, $share->amount, "Week {$weekId} share {$share->id} is wrong, {$where}. ".$this->history());
            }
        }
    }

    private function expectedBalanceCents(int $sisterId): int
    {
        $owed = collect($this->weeks)
            ->filter(fn (array $week): bool => in_array($sisterId, $week['charged'], true))
            ->sum(fn (array $week): int => intdiv($week['total_cents'], 300) * 100);

        $paid = collect($this->payments)->where('sister_id', $sisterId)->sum('cents');

        return $owed - $paid;
    }

    /**
     * Totals weighted toward the edges of floor(total / 3): just under, at, and just over a multiple of $3, under $3, and near the column's maximum.
     */
    private function randomTotalCents(): int
    {
        return match (mt_rand(1, 5)) {
            1 => mt_rand(1, 299),
            2 => mt_rand(1, 1_000) * 300 + mt_rand(-1, 1),
            3 => mt_rand(9_990_000_000, 9_999_999_999),
            default => mt_rand(300, 600_00),
        };
    }

    private function dollars(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * @template T
     *
     * @param  list<T>  $items
     * @return T
     */
    private function pick(array $items): mixed
    {
        return $items[mt_rand(0, count($items) - 1)];
    }

    private function history(): string
    {
        return "Steps:\n  ".implode("\n  ", $this->log);
    }
}
