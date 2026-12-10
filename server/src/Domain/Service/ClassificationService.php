<?php

namespace Zieren\WYT\Domain\Service;

use Zieren\WYT\Domain\Exception\ClassificationNotFoundException;
use Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassLimitMappingRepositoryInterface;
use Zieren\WYT\Domain\ValueObject\ClassificationResult;

class ClassificationService
{
    public function __construct(
        private readonly ClassificationRepositoryInterface $classificationRepository,
        private readonly ClassLimitMappingRepositoryInterface $classLimitMappingRepository
    ) {
    }

    /**
     * @param string[] $titles
     * @param array<int, string|null> $hosts by window, as $titles
     * @return ClassificationResult[]
     */
    public function classify(string $userId, array $titles, array $hosts = []): array
    {
        $results = [];
        foreach ($titles as $i => $title) {
            $classification = $this->classificationRepository->findBestMatch($title, $hosts[$i] ?? null);
            if ($classification === null) {
                throw new ClassificationNotFoundException("Failed to classify '$title' (default class missing?)");
            }
            $results[] = new ClassificationResult(
                $classification->classId,
                $this->classLimitMappingRepository->findLimitIdsByClassAndUser($classification->classId, $userId)
            );
        }
        return $results;
    }
}
