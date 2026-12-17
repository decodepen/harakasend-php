# harakasend-php

Prepared, **not published yet**. PHP 7.4+ with ext-curl. No other dependencies.

```php
require 'vendor/autoload.php';            // or require 'src/HarakaSend.php';
use HarakaSend\Client;
use HarakaSend\HarakaSendException;

$hs = new Client();                       // reads HARAKA_SEND_KEY
try {
    $email = $hs->emails->send([
        'from' => 'Ama <ama@yourdomain.com>',
        'to' => 'kofi@example.com',
        'subject' => 'Your receipt',
        'html' => '<p>Thanks for your order.</p>',
    ], 'order-1042');                     // idempotency key (optional)
    echo $email['id'];
} catch (HarakaSendException $e) {
    echo $e->errorCode, ': ', $e->getMessage();
}
```

Also: `$hs->domains`, `templates`, `webhooks`, `suppressions`, `contacts`, `segments`, `broadcasts`, `automations`, `$hs->event($email, 'user.signed_up')` and `$hs->usage()`.

Check webhooks with `HarakaSend\verify_webhook($rawBody, getallheaders(), 'whsec_...')`, which returns the event or `null`.

**Laravel:** put `HARAKA_SEND_KEY` in `.env`, and bind `new HarakaSend\Client(env('HARAKA_SEND_KEY'))` in a service provider.
