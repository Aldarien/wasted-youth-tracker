<?php

namespace Zieren\WYT\Domain\Service;

use DateTimeImmutable;
use Zieren\WYT\Domain\Defaults;
use Zieren\WYT\Domain\Repository\ActivityReclassificationRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface;

class ActivityReclassificationService
{
    public function __construct(
        private readonly ActivityReclassificationRepositoryInterface $activityRepository,
        private readonly ClassificationRepositoryInterface $classificationRepository
    ) {
    }

    public function reclassify(DateTimeImmutable $fromTime): void
    {
        foreach ($this->activityRepository->findWindowsAfter($fromTime) as ['title' => $title, 'host' => $host]) {
            $classification = $this->classificationRepository->findBestMatch($title, $host);
            if ($classification !== null) {
                $this->activityRepository->updateClassForWindowAfter(
                    $title,
                    $host,
                    $classification->classId,
                    $fromTime
                );
            }
        }
    }

    public function reclassifyForRemoval(int $classId): void
    {
        // Its own rules go first: otherwise a title that matches one of them stays in the class that is about
        // to be deleted, and the database refuses the delete because activity rows still point at it.
        foreach ($this->classificationRepository->findByClassId($classId) as $own) {
            $this->classificationRepository->delete($own->id);
        }
        foreach ($this->activityRepository->findWindowsByClass($classId) as ['title' => $title, 'host' => $host]) {
            $classification = $this->classificationRepository->findBestMatch($title, $host);
            $newClassId = $classification->classId ?? Defaults::DEFAULT_CLASS_ID;
            $this->activityRepository->updateClassForWindow($title, $host, $classId, $newClassId);
        }
    }
}
