<?php

declare(strict_types=1);

namespace Terlicko\Web\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidV7Generator;
use Ramsey\Uuid\UuidInterface;
use Terlicko\Web\Repository\AiHandoffRepository;

/**
 * A question Terka could not answer, passed to the municipal office with the citizen's consent.
 * The citizen's e-mail address is stored only here (needed to answer them and to avoid duplicates).
 */
#[ORM\Entity(repositoryClass: AiHandoffRepository::class)]
#[ORM\Table(name: 'ai_handoffs')]
#[ORM\UniqueConstraint(name: 'uniq_ai_handoffs_message', columns: ['message_id'])]
#[ORM\Index(name: 'idx_ai_handoffs_conversation', columns: ['conversation_id'])]
#[ORM\Index(name: 'idx_ai_handoffs_created', columns: ['created_at'])]
class AiHandoff
{
    public const string STATUS_PENDING = 'pending';
    public const string STATUS_SENT = 'sent';
    public const string STATUS_FAILED = 'failed';

    #[ORM\Id]
    #[ORM\Column(type: 'uuid', unique: true)]
    #[ORM\GeneratedValue(strategy: 'CUSTOM')]
    #[ORM\CustomIdGenerator(class: UuidV7Generator::class)]
    private UuidInterface $id;

    #[ORM\ManyToOne(targetEntity: AiConversation::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AiConversation $conversation;

    /** The assistant answer that did not help */
    #[ORM\ManyToOne(targetEntity: AiMessage::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private AiMessage $message;

    #[ORM\Column(type: Types::STRING, length: 254)]
    private string $email;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $note;

    #[ORM\Column(type: Types::STRING, length: 20)]
    private string $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $sentAt = null;

    public function __construct(
        AiMessage $message,
        string $email,
        ?string $note,
        \DateTimeImmutable $createdAt,
    ) {
        $this->conversation = $message->getConversation();
        $this->message = $message;
        $this->email = $email;
        $this->note = $note;
        $this->createdAt = $createdAt;
    }

    public function getId(): UuidInterface
    {
        return $this->id;
    }

    public function getConversation(): AiConversation
    {
        return $this->conversation;
    }

    public function getMessage(): AiMessage
    {
        return $this->message;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getSentAt(): ?\DateTimeImmutable
    {
        return $this->sentAt;
    }

    public function isSent(): bool
    {
        return $this->status === self::STATUS_SENT;
    }

    /**
     * A failed attempt may be retried, possibly with a corrected address.
     */
    public function retry(string $email, ?string $note): void
    {
        $this->email = $email;
        $this->note = $note;
        $this->status = self::STATUS_PENDING;
    }

    public function markSent(\DateTimeImmutable $sentAt): void
    {
        $this->status = self::STATUS_SENT;
        $this->sentAt = $sentAt;
    }

    public function markFailed(): void
    {
        $this->status = self::STATUS_FAILED;
    }
}
