<?php

namespace Zieren\WYT\Tests\Unit;

use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Slim\Exception\HttpInternalServerErrorException;
use Slim\Exception\HttpNotFoundException;
use Throwable;
use Zieren\WYT\Infrastructure\Http\HttpExceptionMiddleware;
use Zieren\WYT\Infrastructure\Http\RequestLoggingMiddleware;

final class HttpExceptionMiddlewareTest extends TestCase
{
    public function testClientErrorIsLoggedAsACompletedRequestNotAFailure(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $logger->expects($this->once())->method('info')->with(
            'HTTP request completed',
            $this->callback(static fn (array $context): bool => $context['status'] === 404)
        );
        $request = new ServerRequest('GET', '/nowhere');
        $failing = $this->throwing(new HttpNotFoundException($request));
        $inner = new class ($failing) implements RequestHandlerInterface {
            public function __construct(private readonly RequestHandlerInterface $next)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new HttpExceptionMiddleware())->process($request, $this->next);
            }
        };

        $response = (new RequestLoggingMiddleware($logger))->process($request, $inner);

        $this->assertSame(404, $response->getStatusCode());
    }

    /** @return array<string, array{0: Throwable}> */
    public static function failures(): array
    {
        return [
            'application error' => [new RuntimeException('boom')],
            'server error' => [new HttpInternalServerErrorException(new ServerRequest('GET', '/'))],
        ];
    }

    #[DataProvider('failures')]
    public function testFailuresAreLeftToTheFallback(Throwable $failure): void
    {
        $this->expectExceptionObject($failure);

        (new HttpExceptionMiddleware())->process(new ServerRequest('GET', '/'), $this->throwing($failure));
    }

    /** @return array<string, array{0: Throwable}> */
    public static function apiFailures(): array
    {
        return self::failures() + ['type error' => [new \TypeError('secret detail /srv/app/File.php')]];
    }

    #[DataProvider('apiFailures')]
    public function testAParentApiFailureAnswersTheJsonErrorWithoutTheExceptionText(Throwable $failure): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            $this->anything(),
            $this->callback(static fn (array $context): bool => ($context['exception'] ?? null) === $failure)
        );

        $response = (new HttpExceptionMiddleware($logger))
            ->process(new ServerRequest('GET', '/api/parent/v1/children'), $this->throwing($failure));

        $this->assertSame(500, $response->getStatusCode());
        $this->assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        $this->assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $body = (string) $response->getBody();
        $this->assertSame(
            ['error' => ['code' => 'internal_error', 'message' => 'The server failed to handle the request.']],
            json_decode($body, true)
        );
        $this->assertStringNotContainsString($failure->getMessage() === '' ? "\0" : $failure->getMessage(), $body);
    }

    public function testOutsideTheParentApiAFailureIsStillRethrownAndNotLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());
        $failure = new RuntimeException('boom');
        $this->expectExceptionObject($failure);

        (new HttpExceptionMiddleware($logger))
            ->process(new ServerRequest('GET', '/v1/samples'), $this->throwing($failure));
    }

    private function throwing(Throwable $exception): RequestHandlerInterface
    {
        return new class ($exception) implements RequestHandlerInterface {
            public function __construct(private readonly Throwable $exception)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw $this->exception;
            }
        };
    }
}
