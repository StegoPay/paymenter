<?php
/**
 * The real Sql and Billing: Paymenter's database connection, models and helpers.
 */

namespace StegoPay\Paymenter;

use App\Helpers\ExtensionHelper;
use App\Models\Invoice;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

final class LaravelSql implements Sql
{
    public function run(string $sql, array $params = []): int
    {
        return DB::affectingStatement($sql, $params);
    }

    public function one(string $sql, array $params = [])
    {
        $row = DB::selectOne($sql, $params);
        return $row === null ? null : array_values((array) $row)[0];
    }

    public function row(string $sql, array $params = []): ?array
    {
        $row = DB::selectOne($sql, $params);
        return $row === null ? null : (array) $row;
    }
}

final class LaravelBilling implements Billing
{
    /** @var string  the extension name Paymenter knows the gateway by */
    private $extension;

    public function __construct(string $extension)
    {
        $this->extension = $extension;
    }

    public function invoice(int $id): ?array
    {
        $inv = Invoice::with(['items', 'transactions'])->find($id);
        if (!$inv) {
            return null;
        }
        return ['id' => $inv->id, 'user_id' => $inv->user_id, 'status' => (string) $inv->status,
                'remaining' => number_format((float) $inv->remaining, 2, '.', ''), 'currency' => (string) $inv->currency_code];
    }

    public function recordPayment(int $invoiceId, string $paymentId, string $amount): void
    {
        ExtensionHelper::addPayment($invoiceId, $this->extension, $amount, transactionId: $paymentId);
    }

    public function addCredit(int $userId, string $currency, string $amount): void
    {
        // The same way Paymenter adds credit itself (ProcessPaidInvoiceService).
        DB::transaction(function () use ($userId, $currency, $amount) {
            $user = User::where('id', $userId)->lockForUpdate()->firstOrFail();
            $credit = $user->credits()->where('currency_code', $currency)->lockForUpdate()->first();
            if ($credit) {
                $credit->increment('amount', $amount);
            } else {
                $user->credits()->create(['currency_code' => $currency, 'amount' => $amount]);
            }
        });
    }

    public function log(string $level, string $message, array $context = []): void
    {
        Log::$level($message, $context);
    }

    public function cacheGet(string $key): ?string
    {
        $v = Cache::get($key);
        return is_string($v) ? $v : null;
    }

    public function cachePut(string $key, string $value, int $seconds): void
    {
        Cache::put($key, $value, $seconds);
    }

    public function httpGet(string $url): array
    {
        try {
            $r = Http::timeout(8)->get($url);
            return [$r->status(), $r->body()];
        } catch (\Throwable $e) {
            return [0, ''];
        }
    }
}
