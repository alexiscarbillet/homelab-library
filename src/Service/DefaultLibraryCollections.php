<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\Collection;
use App\Entity\User;
use App\Enum\VisibilityEnum;
use Doctrine\Persistence\ManagerRegistry;

class DefaultLibraryCollections
{
    private const array COLLECTIONS = [
        'DS Games' => 'E3F2FD',
        'Ebooks' => 'F3E5F5',
        'GBA Games' => 'FBE9E7',
        'GameCube Games' => 'E8EAF6',
        'Nintendo Switch Games' => 'E8F5E9',
        'PSP Games' => 'FFF3E0',
        'Wii Games' => 'E0F2F1',
    ];

    public function __construct(
        private readonly ManagerRegistry $managerRegistry
    ) {
    }

    public function createFor(User $user): void
    {
        $manager = $this->managerRegistry->getManager();

        foreach (self::COLLECTIONS as $title => $color) {
            $collection = (new Collection())
                ->setOwner($user)
                ->setTitle($title)
                ->setColor($color)
                ->setVisibility(VisibilityEnum::VISIBILITY_PRIVATE)
                ->setCreatedAt(new \DateTimeImmutable())
            ;

            $collection->getChildrenDisplayConfiguration()->setOwner($user);
            $collection->getItemsDisplayConfiguration()->setOwner($user);

            $manager->persist($collection);
        }
    }
}
