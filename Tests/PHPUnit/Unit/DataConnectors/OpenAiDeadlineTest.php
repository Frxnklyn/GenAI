<?php

namespace axenox\GenAI\Tests\PHPUnit\Unit\DataConnectors;

use axenox\GenAI\DataConnectors\ClaudeConnector;
use axenox\GenAI\DataConnectors\OpenAiConnector;
use axenox\GenAI\Exceptions\AiTimeoutError;
use exface\Core\CommonLogic\Selectors\DataConnectorSelector;
use exface\Core\CommonLogic\Workbench;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Verifies real Guzzle request options at the HTTP transport boundary.
 */
class OpenAiDeadlineTest extends TestCase
{
    /**
     * Both provider connectors limit the whole HTTP request to the remaining prompt budget.
     */
    #[DataProvider('connectorClasses')]
    public function testBoundsTransportTimeout(string $class) : void
    {
        $request = new Request('POST', 'https://example.invalid');
        $client = new Client(['handler' => static function ($request, array $options) {
            self::assertGreaterThan(0, $options['timeout']);
            self::assertLessThanOrEqual(2, $options['timeout']);
            return Create::promiseFor(new Response(200, [], 'answer'));
        }]);
        $connector = $this->connector($client, $class);
        $response = (new ReflectionMethod(OpenAiConnector::class, 'sendRequest'))->invoke(
            $connector, $request, hrtime(true) / 1e9 + 2
        );
        self::assertSame('answer', (string) $response->getBody());
    }

    /**
     * A curl timeout remains distinguishable from ordinary connection failures.
     */
    public function testConvertsCurlTimeoutIntoResumableDeadlineError() : void
    {
        $request = new Request('POST', 'https://example.invalid');
        $error = new ConnectException('Operation timed out', $request, null, ['errno' => 28]);
        $client = new Client(['handler' => static fn () => Create::rejectionFor($error)]);
        $this->expectException(AiTimeoutError::class);
        (new ReflectionMethod(OpenAiConnector::class, 'sendRequest'))->invoke(
            $this->connector($client), $request, hrtime(true) / 1e9 + 2
        );
    }

    /**
     * An expired query cannot reach the transport, where timeout zero would mean unlimited.
     */
    public function testExpiredBudgetDoesNotSendRequest() : void
    {
        $client = new Client(['handler' => static function () {
            self::fail('An expired query must not send an HTTP request.');
        }]);
        $this->expectException(AiTimeoutError::class);
        (new ReflectionMethod(OpenAiConnector::class, 'sendRequest'))->invoke(
            $this->connector($client), new Request('POST', 'https://example.invalid'), hrtime(true) / 1e9 - 1
        );
    }

    /**
     * Connection refusal is not presented as an exhausted thinking budget.
     */
    public function testPreservesNonTimeoutConnectionErrors() : void
    {
        $request = new Request('POST', 'https://example.invalid');
        $error = new ConnectException('Connection refused', $request, null, ['errno' => 7]);
        $client = new Client(['handler' => static fn () => Create::rejectionFor($error)]);
        $this->expectExceptionObject($error);
        (new ReflectionMethod(OpenAiConnector::class, 'sendRequest'))->invoke(
            $this->connector($client), $request, hrtime(true) / 1e9 + 2
        );
    }

    /**
     * Provides the two production HTTP connectors.
     */
    public static function connectorClasses() : array
    {
        return ['OpenAI' => [OpenAiConnector::class], 'Claude' => [ClaudeConnector::class]];
    }

    /**
     * Supplies a real HTTP client with an in-memory transport, without connecting to a provider.
     */
    private function connector(Client $client, string $class = OpenAiConnector::class) : OpenAiConnector
    {
        $connector = new $class(new DataConnectorSelector(new Workbench(), $class));
        (new ReflectionMethod(OpenAiConnector::class, 'setClient'))->invoke($connector, $client);
        return $connector;
    }
}
