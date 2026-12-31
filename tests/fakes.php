<?php
/**
 * Just enough of Paymenter and Laravel to load the extension class and test it: the base classes it extends,
 * response()/route(), and fake Sql (SQLite) and Billing (invoices, transactions, credits) behind the store.
 */

namespace App\Attributes {
    #[\Attribute(\Attribute::TARGET_CLASS)]
    class ExtensionMeta
    {
        public function __construct(...$args) {}
    }
}

namespace App\Classes\Extension {
    class Extension
    {
        public function __construct(public $config = []) {}
        public function config($key) { return $this->config[$key] ?? null; }
    }
    abstract class Gateway extends Extension
    {
        abstract public function pay(\App\Models\Invoice $invoice, $total);
    }
}

namespace App\Exceptions {
    class DisplayException extends \Exception {}
}

namespace App\Models {
    class Invoice
    {
        public $id;
        public function __construct(int $id) { $this->id = $id; }
    }
}

namespace Illuminate\Http {
    class Request
    {
        private $body;
        private $headers;
        public function __construct(string $body, array $headers) { $this->body = $body; $this->headers = array_change_key_case($headers); }
        public function getContent() { return $this->body; }
        public function header($name) { return $this->headers[strtolower($name)] ?? null; }
    }
}

namespace {
    function route($name, $params = null)
    {
        if ($name === 'invoices.show') {
            return 'https://panel.example/invoices/' . $params->id;
        }
        if (!empty($GLOBALS['route_missing'])) {
            throw new InvalidArgumentException("Route [$name] not defined.");
        }
        return 'https://panel.example/extensions/gateways/stegopay/webhook';
    }

    function url($path) { return 'https://panel.example' . $path; }

    final class FakeResponse
    {
        public $body;
        public $status;
        public $headers = [];
        public function __construct($body, $status) { $this->body = $body; $this->status = $status; }
        public function header($k, $v) { $this->headers[$k] = $v; return $this; }
    }

    function response($body, $status) { return new FakeResponse($body, $status); }

    /** What view() returns in Laravel, reduced to the view's name and data. */
    final class FakeView
    {
        public $name;
        public $data;
        public function __construct($name, $data) { $this->name = $name; $this->data = $data; }
    }

    function view($name, $data = []) { return new FakeView($name, $data); }

    final class FakeSql implements StegoPay\Paymenter\Sql
    {
        public $pdo;
        public function __construct() { $this->pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
        public function run(string $sql, array $params = []): int { $st = $this->pdo->prepare($sql); $st->execute($params); return $st->rowCount(); }
        public function one(string $sql, array $params = []) { $st = $this->pdo->prepare($sql); $st->execute($params); $v = $st->fetchColumn(); return $v === false ? null : $v; }
        public function row(string $sql, array $params = []): ?array { $st = $this->pdo->prepare($sql); $st->execute($params); $r = $st->fetch(PDO::FETCH_ASSOC); return $r ?: null; }
    }

    /** Paymenter's side: invoices with a total, transactions (unique per invoice + transaction id, like addPayment), credits. */
    final class FakeBilling implements StegoPay\Paymenter\Billing
    {
        public $invoices = [];       // id => ['id', 'user_id', 'status', 'total', 'currency']
        public $transactions = [];   // [invoice, transaction_id, amount]
        public $credits = [];        // "user:currency" => amount
        public $logs = [];
        public $cache = [];
        public $http = [];           // urls requested
        public $rates = ['EUR' => 1.087, 'GBP' => 1.27];
        public $ratesDown = false;

        public function invoice(int $id): ?array
        {
            if (!isset($this->invoices[$id])) { return null; }
            $i = $this->invoices[$id];
            $paid = 0.0;
            foreach ($this->transactions as $t) { if ($t[0] === $id) { $paid += (float) $t[2]; } }
            return ['id' => $id, 'user_id' => $i['user_id'], 'status' => $i['status'],
                    'remaining' => number_format($i['total'] - $paid, 2, '.', ''), 'currency' => $i['currency']];
        }
        public function recordPayment(int $invoiceId, string $paymentId, string $amount): void
        {
            foreach ($this->transactions as $k => $t) {
                if ($t[0] === $invoiceId && $t[1] === $paymentId) { $this->transactions[$k][2] = $amount; return; }   // firstOrNew
            }
            $this->transactions[] = [$invoiceId, $paymentId, $amount];
            if ((float) $this->invoice($invoiceId)['remaining'] <= 0 && $this->invoices[$invoiceId]['status'] === 'pending') {
                $this->invoices[$invoiceId]['status'] = 'paid';   // InvoiceSettlementListener
            }
        }
        public function addCredit(int $userId, string $currency, string $amount): void
        {
            $k = "$userId:$currency";
            $this->credits[$k] = number_format(($this->credits[$k] ?? 0) + (float) $amount, 2, '.', '');
        }
        public function log(string $level, string $message, array $context = []): void { $this->logs[] = [$level, $message, $context]; }
        public function cacheGet(string $key): ?string { return $this->cache[$key] ?? null; }
        public function cachePut(string $key, string $value, int $seconds): void { $this->cache[$key] = $value; }
        public function httpGet(string $url): array
        {
            $this->http[] = $url;
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            if ($this->ratesDown) { return [0, '']; }
            if (!isset($this->rates[$q['base'] ?? ''])) { return [404, '{"message":"not found"}']; }
            return [200, json_encode(['amount' => 1.0, 'base' => $q['base'], 'rates' => ['USD' => $this->rates[$q['base']]]])];
        }
    }
}
