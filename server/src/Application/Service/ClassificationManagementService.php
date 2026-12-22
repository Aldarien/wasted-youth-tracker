<?php

namespace Zieren\WYT\Application\Service;

use InvalidArgumentException;
use Zieren\WYT\Application\Service\Contract\ClassificationManagementServiceInterface;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Entity\Classification;
use Zieren\WYT\Domain\Exception\CannotModifyDefaultClassificationException;
use Zieren\WYT\Domain\Exception\ClassificationNotFoundException;
use Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;

class ClassificationManagementService implements ClassificationManagementServiceInterface
{
    public function __construct(
        private readonly ClassificationRepositoryInterface $classificationRepository,
        private readonly ClassRepositoryInterface $classRepository
    ) {
    }

    public function addClassification(int $classId, int $priority, string $regex): int
    {
        if ($this->classRepository->findById($classId) === null) {
            throw new InvalidArgumentException('Unknown activity.');
        }
        return $this->classificationRepository->save(new Classification(0, $classId, $priority, $regex));
    }

    public function addSite(int $classId, string $host): int
    {
        if ($classId === Defaults::DEFAULT_CLASS_ID) {
            throw new InvalidArgumentException('"Everything else" cannot list sites.');
        }
        if ($this->classificationRepository->findSite($host) !== null) {
            throw new InvalidArgumentException('That site is already listed under an activity.');
        }
        return $this->classificationRepository->save(
            new Classification(0, $classId, 0, $host, Classification::KIND_SITE)
        );
    }

    public function changeClassification(int $classificationId, string $regex, int $priority): void
    {
        if ($classificationId === Defaults::DEFAULT_CLASSIFICATION_ID) {
            throw new CannotModifyDefaultClassificationException('Cannot change default classification');
        }
        $classification = $this->classificationRepository->findById($classificationId);
        if (!$classification) {
            throw new ClassificationNotFoundException('Classification not found');
        }
        $this->classificationRepository->update(
            new Classification($classificationId, $classification->classId, $priority, $regex, $classification->kind)
        );
    }

    public function removeClassification(int $classificationId): void
    {
        if ($classificationId === Defaults::DEFAULT_CLASSIFICATION_ID) {
            throw new CannotModifyDefaultClassificationException('Cannot delete default classification');
        }
        $this->classificationRepository->delete($classificationId);
    }
}
