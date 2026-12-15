---
sidebar_position: 16
title: Account
---

The account's settings, written with the REST key (no user session): the sender domain's validation and the account's webhooks. For the latest campaign (with its `id` and `type`) see [`campaigns()->getLatestCampaign()`](./campaigns.md#getlatestcampaign).

## Access module

```php
$accountApi = $client->account();
```

## `validateDomain`

**POST** `/validate-domain`: re-checks the account's sender domain DNS now.

**Response**

- `bool`: `true` when valid (the platform records the validation), `false` when the platform answers 422 ("Domain cannot be validated"). Other errors are thrown.

```php
if (!$accountApi->validateDomain()) {
    // the domain's DNS records are not valid yet
}
```

## `upsertWebhooks`

**POST** `/shopify_webhooks` (the platform's route name) with `action=upsert`: creates or updates the account's webhooks. Each item is matched on `event_type` + `destination_url` (exact); other webhooks are not touched. The webhooks are POST, Bearer `token`, enabled, visible in Settings → Webhooks. Idempotent; a new token replaces the old one.

**Input**

- `token` (`string`, required, at most 255 characters): the Bearer token the platform sends.
- `webhooks` (`list<array>`, 1 to 20 items):
  - `event_type` (`string`): a webhook event, e.g. `contact_subscribed`, `contact_unsubscribed`, `sms_subscribed`, `sms_unsubscribed`, `contact_updated`
  - `destination_url` (`string`, at most 2048 characters): `https://` only (`http://` is accepted only when the client talks to a plain-http, i.e. local, platform)
  - `json` (`string`, required): the body template, a JSON object; `{{client_email}}`-style variables are allowed as values

**Response**

- `array`: `{result: true, webhooks: {<event_type>: "created"|"updated"}}`

**Errors**

- Invalid input is rejected before the request (`ValidationException`), with the platform's rules; a platform-side refusal (e.g. a non-public URL) answers 422, thrown as `ApiException` with code `422` and the platform's message.

```php
$result = $accountApi->upsertWebhooks($token, [
    [
        'event_type' => 'contact_subscribed',
        'destination_url' => 'https://hooks.example.com/tm/subscribed',
        'json' => '{"email":"{{client_email}}","phone":"{{client_phone}}"}',
    ],
]);
```

## `deleteWebhooks`

**POST** `/shopify_webhooks` with `action=delete`: deletes the webhooks with each item's `event_type` + `destination_url`. A missing webhook is not an error. Allowed on a closed or suspended account.

**Input**

- `webhooks` (`list<array>`, 1 to 20 items): `event_type`, `destination_url` (same rules as above); `json` may be present and is not sent.

**Response**

- `array`: `{result: true, webhooks: {<event_type>: "deleted"|"missing"}}`

## Source references

- API methods: `src/Api/AccountApi.php`
- DTOs: `src/DTO/Account/*.php`
- Examples in tests: `tests/AccountApiTest.php`
