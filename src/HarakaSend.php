<?php
// harakasend/harakasend-php: small client for the Haraka Send API. PHP 7.4+, needs ext-curl and ext-json.
namespace HarakaSend;

class HarakaSendException extends \Exception {
    public $errorCode; public $status; public $retryAfter;
    public function __construct($code, $message, $status = null, $retryAfter = null) {
        parent::__construct($message); $this->errorCode = $code; $this->status = $status; $this->retryAfter = $retryAfter;
    }
}

class Resource {
    protected $c; protected $path;
    public function __construct(Client $c, string $path) { $this->c = $c; $this->path = $path; }
    protected function p($id = null, $sub = null) { return $this->path . ($id !== null ? '/' . rawurlencode((string)$id) : '') . ($sub ? '/' . $sub : ''); }
    public function create(array $body) { return $this->c->request('POST', $this->path, $body); }
    public function list(array $query = []) { return $this->c->request('GET', $this->path . Client::qs($query)); }
    public function get($id) { return $this->c->request('GET', $this->p($id)); }
    public function update($id, array $body) { return $this->c->request('PATCH', $this->p($id), $body); }
    public function remove($id) { return $this->c->request('DELETE', $this->p($id)); }
}

class Emails extends Resource {
    public function send(array $email, ?string $idempotencyKey = null) { return $this->c->request('POST', '/emails', $email, $idempotencyKey); }
    public function batch(array $emails, ?string $idempotencyKey = null) { return $this->c->request('POST', '/emails/batch', $emails, $idempotencyKey); }
    public function cancel($id) { return $this->c->request('POST', $this->p($id, 'cancel'), new \stdClass()); }
}
class Domains extends Resource { public function verify($id) { return $this->c->request('POST', $this->p($id, 'verify'), new \stdClass()); } }
class Templates extends Resource { public function render($id, array $variables) { return $this->c->request('POST', $this->p($id, 'render'), ['variables' => $variables]); } }
class Webhooks extends Resource { public function test($id) { return $this->c->request('POST', $this->p($id, 'test'), new \stdClass()); } }
class Suppressions extends Resource { public function add($emails) { return $this->c->request('POST', '/suppressions', ['emails' => (array)$emails]); } }
class Contacts extends Resource {
    public function upsert(array $contact) { return $this->create($contact); }
    public function batch(array $contacts) { return $this->c->request('POST', '/contacts/batch', $contacts); }
}
class Segments extends Resource { public function preview(array $filter) { return $this->c->request('POST', '/segments/preview', ['filter' => $filter]); } }
class Broadcasts extends Resource { public function send($id) { return $this->c->request('POST', $this->p($id, 'send'), new \stdClass()); } }
class Automations extends Resource { public function draft(string $description, ?string $from = null) { return $this->c->request('POST', '/automations/draft', ['description' => $description, 'from' => $from]); } }

class Client {
    const VERSION = '0.1.0';
    public $emails, $domains, $templates, $webhooks, $suppressions, $contacts, $segments, $broadcasts, $automations;
    private $key; private $base; private $timeout;

    public function __construct(?string $apiKey = null, array $opts = []) {
        $this->key = $apiKey ?: getenv('HARAKA_SEND_KEY');
        if (!$this->key) throw new \InvalidArgumentException('Haraka Send: pass an API key or set HARAKA_SEND_KEY.');
        $this->base = rtrim($opts['base_url'] ?? (getenv('HARAKA_SEND_BASE_URL') ?: 'https://api.harakasend.com'), '/');
        $this->timeout = $opts['timeout'] ?? 30;
        $this->emails = new Emails($this, '/emails'); $this->domains = new Domains($this, '/domains');
        $this->templates = new Templates($this, '/templates'); $this->webhooks = new Webhooks($this, '/webhooks');
        $this->suppressions = new Suppressions($this, '/suppressions'); $this->contacts = new Contacts($this, '/contacts');
        $this->segments = new Segments($this, '/segments'); $this->broadcasts = new Broadcasts($this, '/broadcasts');
        $this->automations = new Automations($this, '/automations');
    }
    public function usage() { return $this->request('GET', '/usage'); }
    public function event(string $email, string $event, array $contact = []) { return $this->request('POST', '/events', array_merge($contact, ['email' => $email, 'event' => $event])); }
    public static function qs(array $q) { $q = array_filter($q, function ($v) { return $v !== null; }); return $q ? '?' . http_build_query($q) : ''; }

    public function request(string $method, string $path, $body = null, ?string $idempotencyKey = null) {
        $h = ['Authorization: Bearer ' . $this->key, 'User-Agent: harakasend-php/' . self::VERSION, 'Accept: application/json'];
        $ch = curl_init($this->base . $path);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $this->timeout, CURLOPT_HEADER => true]);
        if ($body !== null) { $h[] = 'Content-Type: application/json'; curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body)); }
        if ($idempotencyKey) $h[] = 'Idempotency-Key: ' . str_replace(["\r", "\n"], '', $idempotencyKey);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $raw = curl_exec($ch);
        if ($raw === false) { $m = curl_error($ch); curl_close($ch); throw new HarakaSendException('network_error', $m); }
        $status = curl_getinfo($ch, CURLINFO_HTTP_CODE); $hs = curl_getinfo($ch, CURLINFO_HEADER_SIZE); curl_close($ch);
        $headers = substr($raw, 0, $hs); $json = json_decode(substr($raw, $hs), true);
        if ($status >= 400) {
            $e = $json['error'] ?? [];
            $ra = preg_match('/^retry-after:\s*(\d+)/mi', $headers, $m) ? (int)$m[1] : null;
            throw new HarakaSendException($e['code'] ?? 'http_' . $status, $e['message'] ?? 'HTTP ' . $status, $status, $ra);
        }
        return $json ?? [];
    }
}

// Check a webhook from Haraka Send. Returns the event as an array, or null if the signature or time is wrong.
function verify_webhook(string $body, array $headers, string $secret, int $tolerance = 300): ?array {
    $h = array_change_key_case($headers, CASE_LOWER);
    $id = $h['webhook-id'] ?? null; $ts = $h['webhook-timestamp'] ?? null; $sig = $h['webhook-signature'] ?? null;
    if (!$id || !$ts || !$sig || !$secret || !ctype_digit((string)$ts) || abs(time() - (int)$ts) > $tolerance) return null;
    $key = base64_decode(strpos($secret, 'whsec_') === 0 ? substr($secret, 6) : $secret);
    $want = base64_encode(hash_hmac('sha256', "$id.$ts.$body", $key, true));
    foreach (explode(' ', $sig) as $part) { $v = explode(',', $part, 2); if (hash_equals($want, $v[1] ?? '')) { $j = json_decode($body, true); return is_array($j) ? $j : null; } }
    return null;
}
