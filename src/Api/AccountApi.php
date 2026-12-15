<?php

declare(strict_types=1);

namespace NotificationService\Sdk\Internal;

use GuzzleHttp\Exception\GuzzleException;
use JsonException;
use TheMarketer\ApiClient\Common\AbstractApi;
use TheMarketer\ApiClient\DTO\Account\Webhooks;
use TheMarketer\ApiClient\Exception\ApiException;
use TheMarketer\ApiClient\Exception\CustomerNotFoundException;
use TheMarketer\ApiClient\Exception\MethodNotAllowedException;
use TheMarketer\ApiClient\Exception\UnauthorizedException;
use TheMarketer\ApiClient\Exception\ValidationException;

/**
 * The account's settings, written with the REST key: the sender domain's validation and the account's webhooks.
 * For the latest campaign see {@see CampaignsApi::getLatestCampaign()}.
 */
class AccountApi extends AbstractApi
{
    private const VALIDATION_FAILED = 422;

    /**
     * `POST /validate-domain`: re-checks the account's sender domain DNS now. True when it is valid (the platform
     * then records the validation); false when the platform answers 422 ("Domain cannot be validated").
     * Any other error is thrown.
     *
     * @throws UnauthorizedException
     * @throws CustomerNotFoundException
     * @throws MethodNotAllowedException
     * @throws ApiException
     * @throws ValidationException
     * @throws JsonException
     * @throws GuzzleException
     */
    public function validateDomain(): bool
    {
        try {
            $this->context->rest->post('/validate-domain');
        } catch (ApiException $e) {
            if ($e->getCode() === self::VALIDATION_FAILED) {
                return false;
            }

            throw $e;
        }

        return true;
    }

    /**
     * Creates or updates (`POST /shopify_webhooks`, `action=upsert`), for each item, the account's webhook with the
     * same `event_type` and `destination_url` (POST, Bearer `$token`, enabled); other webhooks are not touched.
     * Idempotent; a new token replaces the old one (rotation).
     *
     * Answers `{result: true, webhooks: {<event_type>: "created"|"updated"}}`. A field error answers 422
     * (`{result: false, error, message}`), thrown as {@see ApiException} with code 422.
     *
     * @param string                                                                    $token    the Bearer token the platform will send, at most 255 characters
     * @param list<array{event_type: string, destination_url: string, json: string}> $webhooks 1 to 20 items; `json` is the body template, a JSON object
     *                                                                                            (`{{client_email}}`-style variables allowed); `destination_url` is https://
     *
     * @return array{result: bool, webhooks: array<string, string>}
     *
     * @throws ValidationException
     * @throws UnauthorizedException
     * @throws CustomerNotFoundException
     * @throws MethodNotAllowedException
     * @throws ApiException
     * @throws JsonException
     * @throws GuzzleException
     */
    public function upsertWebhooks(string $token, array $webhooks): array
    {
        return $this->webhooks([
            'action' => Webhooks::ACTION_UPSERT,
            'token' => $token,
            'webhooks' => $webhooks,
        ]);
    }

    /**
     * Deletes (`POST /shopify_webhooks`, `action=delete`) the account's webhooks with each item's `event_type` and
     * `destination_url`. A webhook that does not exist is not an error. Allowed on a closed or suspended account (so
     * an integration can clean up after itself).
     *
     * Answers `{result: true, webhooks: {<event_type>: "deleted"|"missing"}}`.
     *
     * @param list<array{event_type: string, destination_url: string, json?: string|null}> $webhooks 1 to 20 items; `json` is not sent
     *
     * @return array{result: bool, webhooks: array<string, string>}
     *
     * @throws ValidationException
     * @throws UnauthorizedException
     * @throws CustomerNotFoundException
     * @throws MethodNotAllowedException
     * @throws ApiException
     * @throws JsonException
     * @throws GuzzleException
     */
    public function deleteWebhooks(array $webhooks): array
    {
        return $this->webhooks([
            'action' => Webhooks::ACTION_DELETE,
            'webhooks' => $webhooks,
        ]);
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function webhooks(array $data): array
    {
        // The platform accepts http:// destinations only when it runs locally; a plain-http REST URL means a local one.
        $data['allow_http'] = str_starts_with(strtolower($this->context->config->restUrl()), 'http://');
        $dto = Webhooks::validateAndCreate($data);

        return $this->context->rest->post('/shopify_webhooks', $dto->toApiPayload());
    }
}
