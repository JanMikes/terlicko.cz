<?php

declare(strict_types=1);

namespace Terlicko\Web\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Terlicko\Web\Entity\AiConversation;
use Terlicko\Web\Entity\AiHandoff;
use Terlicko\Web\Entity\AiMessage;

/**
 * @extends ServiceEntityRepository<AiHandoff>
 */
final class AiHandoffRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, AiHandoff::class);
    }

    public function findByMessage(AiMessage $message): ?AiHandoff
    {
        return $this->findOneBy(['message' => $message]);
    }

    /**
     * IDs of the conversation's messages that were already passed to the office.
     *
     * @return array<string, true> message id => true
     */
    public function findSentMessageIds(AiConversation $conversation): array
    {
        /** @var array<array{id: string}> $rows */
        $rows = $this->createQueryBuilder('h')
            ->select('IDENTITY(h.message) AS id')
            ->where('h.conversation = :conversation')
            ->andWhere('h.status = :status')
            ->setParameter('conversation', $conversation->getId(), 'uuid')
            ->setParameter('status', AiHandoff::STATUS_SENT)
            ->getQuery()
            ->getArrayResult();

        $ids = [];
        foreach ($rows as $row) {
            $ids[$row['id']] = true;
        }

        return $ids;
    }
}
