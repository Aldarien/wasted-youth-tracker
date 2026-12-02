<?php

namespace Zieren\WYT\Application\Action;

use Nyholm\Psr7\Stream;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Zieren\WYT\Application\Service\ClientPackageService;
use Zieren\WYT\Domain\Audit\AuditLogger;
use Zieren\WYT\Domain\Clock;
use Zieren\WYT\Infrastructure\Http\RequireParentSession;

/**
 * GET /downloads/windows-client: streams the newest installer from CLIENT_MSI_DIR. No file name
 * is taken from the request; 404 when the feature is off or no installer is there.
 */
final class GetClientDownloadAction
{
    public function __construct(
        private readonly ClientPackageService $packages,
        private readonly AuditLogger $audit,
        private readonly Clock $clock
    ) {
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $package = $this->packages->latest();
        $handle = $package === null ? null : $this->packages->open($package);
        if ($package === null || $handle === null) {
            return $response->withStatus(404);
        }
        $stat = fstat($handle);
        $size = $stat === false ? $package->size : $stat['size'];

        $parentId = $request->getAttribute(RequireParentSession::PARENT_ID_ATTRIBUTE);
        $this->audit->record(
            is_int($parentId) ? $parentId : null,
            'DownloadWindowsClient',
            $package->fileName,
            (string) json_encode(['sha256' => $package->sha256]),
            $this->clock->now()->getTimestamp()
        );

        return $response
            ->withBody(Stream::create($handle))
            ->withHeader('Content-Type', 'application/octet-stream')
            ->withHeader('Content-Disposition', 'attachment; filename="' . $package->fileName . '"')
            ->withHeader('Content-Length', (string) $size)
            ->withHeader('Cache-Control', 'no-store');
    }
}
