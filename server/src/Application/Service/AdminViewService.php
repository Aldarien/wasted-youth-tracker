<?php

namespace Zieren\WYT\Application\Service;

use Zieren\WYT\Application\ViewModel\AdminPageView;
use Zieren\WYT\Domain\Entity\User;
use Zieren\WYT\Domain\Repository\ClassRepositoryInterface;
use Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface;
use Zieren\WYT\Domain\Repository\ConfigRepositoryInterface;
use Zieren\WYT\Domain\Repository\UserRepositoryInterface;

class AdminViewService
{
    public function __construct(
        private readonly UserRepositoryInterface $userRepository,
        private readonly ClassRepositoryInterface $classRepository,
        private readonly ClassificationRepositoryInterface $classificationRepository,
        private readonly ConfigRepositoryInterface $configRepository
    ) {
    }

    public function getPageData(): AdminPageView
    {
        $users = $this->userRepository->findAll();

        return new AdminPageView(
            $users,
            $this->classRepository->findAll(),
            $this->classificationRepository->findAllGroupedByClassId(),
            $this->configRepository->findAllLimitConfigsForUsers(array_map(fn (User $user): string => $user->id, $users))
        );
    }
}
