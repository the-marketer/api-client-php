<?php

declare(strict_types=1);

namespace Tests;

use GuzzleHttp\Psr7\Response;
use NotificationService\Sdk\Internal\AccountApi;
use NotificationService\Sdk\Internal\CampaignsApi;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use TheMarketer\ApiClient\Common\Config;
use TheMarketer\ApiClient\Exception\ApiException;
use TheMarketer\ApiClient\Exception\UnauthorizedException;
use TheMarketer\ApiClient\Exception\ValidationException;

final class AccountApiTest extends TestCase
{
    /**
     * @return array{0: AccountApi, 1: \stdClass}
     */
    private function apiWithMockResponses(Response ...$responses): array
    {
        return $this->createApiWithMock(AccountApi::class, ...$responses);
    }

    private static function jsonResponse(mixed $body, int $status = 200): Response
    {
        return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, string>
     */
    private function queryOf(RequestInterface $request): array
    {
        parse_str($request->getUri()->getQuery(), $query);

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function bodyOf(RequestInterface $request): array
    {
        return json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
    }

    public function testValidateDomainIsTrueOnSuccess(): void
    {
        [$api, $container] = $this->apiWithMockResponses(new Response(200, [], 'true'));

        $this->assertTrue($api->validateDomain());

        $request = $this->lastRequest($container);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/api/v1/validate-domain', $request->getUri()->getPath());
    }

    public function testValidateDomainIsFalseWhenThePlatformAnswers422(): void
    {
        [$api] = $this->apiWithMockResponses(self::jsonResponse(['message' => 'Domain cannot be validated'], 422));

        $this->assertFalse($api->validateDomain());
    }

    public function testValidateDomainThrowsOtherErrors(): void
    {
        [$api] = $this->apiWithMockResponses(self::jsonResponse(['message' => 'Unauthorized'], 401));

        $this->expectException(UnauthorizedException::class);

        $api->validateDomain();
    }

    public function testValidateDomainThrowsServerErrors(): void
    {
        [$api] = $this->apiWithMockResponses(new Response(500, [], 'boom'));

        $this->expectException(ApiException::class);
        $this->expectExceptionCode(500);

        $api->validateDomain();
    }

    public function testLatestCampaignCarriesIdAndType(): void
    {
        $answer = ['id' => '6650f0a1b2c3d4e5f6a7b8c9', 'type' => 'email', 'status' => 'sent', 'subject_line' => 'Spring'];
        [$api, $container] = $this->createApiWithMock(CampaignsApi::class, self::jsonResponse($answer));

        $result = $api->getLatestCampaign();

        $this->assertSame('6650f0a1b2c3d4e5f6a7b8c9', $result['id']);
        $this->assertSame('email', $result['type']);
        $this->assertSame('/api/v1/get-latest-campaign', $this->lastRequest($container)->getUri()->getPath());
    }

    /**
     * @return list<array<string, string>>
     */
    private static function sampleWebhooks(string $scheme = 'https'): array
    {
        return [
            [
                'event_type' => 'contact_subscribed',
                'destination_url' => $scheme . '://hooks.example/tm/subscribed',
                'json' => '{"email":"{{client_email}}","phone":"{{client_phone}}"}',
            ],
            [
                'event_type' => 'contact_unsubscribed',
                'destination_url' => $scheme . '://hooks.example/tm/unsubscribed',
                'json' => '{"email":"{{client_email}}"}',
            ],
        ];
    }

    public function testUpsertWebhooksPostsTheContract(): void
    {
        $answer = ['result' => true, 'webhooks' => ['contact_subscribed' => 'created', 'contact_unsubscribed' => 'updated']];
        [$api, $container] = $this->apiWithMockResponses(self::jsonResponse($answer));

        $this->assertSame($answer, $api->upsertWebhooks(str_repeat('t', 64), self::sampleWebhooks()));

        $request = $this->lastRequest($container);
        $this->assertSame('POST', $request->getMethod());
        $this->assertSame('/api/v1/shopify_webhooks', $request->getUri()->getPath());
        $this->assertSame(['k' => self::MOCK_API_KEY, 'u' => self::MOCK_DOMAIN], $this->queryOf($request));
        $this->assertSame([
            'action' => 'upsert',
            'token' => str_repeat('t', 64),
            'webhooks' => self::sampleWebhooks(),
        ], $this->bodyOf($request));
    }

    public function testDeleteWebhooksSendsNoTokenAndNoJson(): void
    {
        $answer = ['result' => true, 'webhooks' => ['contact_subscribed' => 'deleted', 'contact_unsubscribed' => 'missing']];
        [$api, $container] = $this->apiWithMockResponses(self::jsonResponse($answer));

        $this->assertSame($answer, $api->deleteWebhooks(self::sampleWebhooks()));

        $this->assertSame([
            'action' => 'delete',
            'webhooks' => array_map(
                static fn(array $w): array => ['event_type' => $w['event_type'], 'destination_url' => $w['destination_url']],
                self::sampleWebhooks(),
            ),
        ], $this->bodyOf($this->lastRequest($container)));
    }

    public function testDeleteWebhooksNeedsNoJson(): void
    {
        [$api, $container] = $this->apiWithMockResponses(self::jsonResponse(['result' => true, 'webhooks' => []]));

        $api->deleteWebhooks([['event_type' => 'contact_updated', 'destination_url' => 'https://c.example/x']]);

        $this->assertCount(1, $container->requests);
    }

    /**
     * @return iterable<string, array{0: string, 1: list<array<string, mixed>>, 2: string}>
     */
    public static function invalidUpserts(): iterable
    {
        $ok = self::sampleWebhooks();

        yield 'blank token' => ['  ', $ok, 'token is required on upsert.'];
        yield 'token too long' => [str_repeat('t', 256), $ok, 'token'];
        yield 'no webhooks' => ['tok', [], 'webhooks must not be empty.'];
        yield 'more than 20 webhooks' => ['tok', array_fill(0, 21, $ok[0]), 'webhooks must hold at most 20 items.'];
        yield 'http destination' => ['tok', self::sampleWebhooks('http'), 'destination_url must start with https://.'];
        yield 'missing json' => ['tok', [['event_type' => 'contact_subscribed', 'destination_url' => 'https://c.example/x']], 'json is required on upsert.'];
        yield 'json not an object' => ['tok', [['event_type' => 'contact_subscribed', 'destination_url' => 'https://c.example/x', 'json' => '["a"]']], 'json must be a valid JSON object.'];
        yield 'invalid json' => ['tok', [['event_type' => 'contact_subscribed', 'destination_url' => 'https://c.example/x', 'json' => '{email}']], 'json must be a valid JSON object.'];
        yield 'bad event type' => ['tok', [['event_type' => 'Contact Subscribed', 'destination_url' => 'https://c.example/x', 'json' => '{}']], 'event_type'];
        yield 'url too long' => ['tok', [['event_type' => 'contact_subscribed', 'destination_url' => 'https://c.example/' . str_repeat('a', 2048), 'json' => '{}']], 'destination_url'];
    }

    /**
     * @param list<array<string, mixed>> $webhooks
     */
    #[DataProvider('invalidUpserts')]
    public function testUpsertWebhooksRejectsWhatThePlatformRejects(string $token, array $webhooks, string $message): void
    {
        [$api, $container] = $this->apiWithMockResponses();

        try {
            $api->upsertWebhooks($token, $webhooks);
            $this->fail('An invalid upsert must throw.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }

        $this->assertSame([], $container->requests);
    }

    public function testUpsertWebhooksDropsUnknownItemKeys(): void
    {
        [$api, $container] = $this->apiWithMockResponses(self::jsonResponse(['result' => true, 'webhooks' => []]));

        $webhooks = self::sampleWebhooks();
        $webhooks[0]['method'] = 'GET';
        $api->upsertWebhooks('tok', $webhooks);

        $this->assertSame(self::sampleWebhooks(), $this->bodyOf($this->lastRequest($container))['webhooks']);
    }

    public function testDeleteWebhooksAlsoNeedsHttps(): void
    {
        [$api] = $this->apiWithMockResponses();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('destination_url must start with https://.');

        $api->deleteWebhooks(self::sampleWebhooks('http'));
    }

    public function testHttpDestinationsAreAllowedAgainstAPlainHttpPlatform(): void
    {
        [$api, $container] = $this->createApiWithMockUsingConfig(
            new Config(self::MOCK_DOMAIN, self::MOCK_API_KEY, 'http://sendm.test'),
            AccountApi::class,
            self::jsonResponse(['result' => true, 'webhooks' => ['contact_subscribed' => 'created']]),
        );

        $api->upsertWebhooks('tok', [self::sampleWebhooks('http')[0]]);

        $this->assertSame('http://sendm.test/api/v1/shopify_webhooks', (string) $this->lastRequest($container)->getUri()->withQuery(''));
    }

    public function testWebhooksSurfacesThePlatform422(): void
    {
        [$api] = $this->apiWithMockResponses(self::jsonResponse(
            ['result' => false, 'error' => 'The webhooks.0.destination_url must target a public URL.', 'message' => 'The webhooks.0.destination_url must target a public URL.'],
            422,
        ));

        try {
            $api->upsertWebhooks('tok', self::sampleWebhooks());
            $this->fail('A 422 must throw.');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getCode());
            $this->assertSame('The webhooks.0.destination_url must target a public URL.', $e->getMessage());
        }
    }
}
