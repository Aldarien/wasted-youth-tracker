<?php

namespace Zieren\WYT\Application\Service;

/** The Windows client installer (.msi) a parent can download from the app. */
final class ClientPackage
{
    public function __construct(
        public readonly string $fileName,
        public readonly string $path,
        public readonly ?string $version,
        public readonly int $size,
        public readonly int $modifiedAt,
        public readonly string $sha256,
        public readonly string $kind = ClientPackageService::KIND_MSI
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'fileName' => $this->fileName,
            'version' => $this->version,
            'size' => $this->size,
            'sizeMb' => round($this->size / 1048576, 1),
            'modifiedAt' => $this->modifiedAt,
            'sha256' => $this->sha256,
            'kind' => $this->kind,
        ];
    }
}
