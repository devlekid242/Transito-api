<?php

declare(strict_types=1);

namespace App\Tests;

use App\Entity\Admin;
use App\Entity\Agent;
use App\Entity\FAQ;
use App\Entity\FAQAudience;
use App\Entity\NotificationUserState;
use App\Entity\Reservation;
use App\Entity\Ticket;
use App\Entity\Trip;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

final class MappingAttributesTest extends TestCase
{
    public function testBidirectionalOwningAssociationsDeclareTheirInverseProperties(): void
    {
        self::assertSame('trips', $this->association(Trip::class, 'agency', ORM\ManyToOne::class)->inversedBy);
        self::assertSame('reservations', $this->association(Reservation::class, 'trip', ORM\ManyToOne::class)->inversedBy);
        self::assertSame('tickets', $this->association(Ticket::class, 'reservation', ORM\ManyToOne::class)->inversedBy);
        self::assertSame('admin', $this->association(Admin::class, 'user', ORM\OneToOne::class)->inversedBy);
        self::assertSame('agent', $this->association(Agent::class, 'user', ORM\OneToOne::class)->inversedBy);
    }

    public function testNotificationUserStateHasNoUnmappedInverseProperty(): void
    {
        self::assertNull(
            $this->association(NotificationUserState::class, 'notification', ORM\ManyToOne::class)->inversedBy
        );
    }

    public function testFaqTimestampsUseMutableDateTimeColumns(): void
    {
        self::assertSame(Types::DATETIME_MUTABLE, $this->column(FAQ::class, 'createdAt')->type);

        $updatedAt = $this->column(FAQ::class, 'updatedAt');
        self::assertSame(Types::DATETIME_MUTABLE, $updatedAt->type);
        self::assertTrue($updatedAt->nullable);
    }

    public function testFaqAudienceUsesBackedEnumAndDefaultsToAll(): void
    {
        $faq = new FAQ();
        self::assertSame(FAQAudience::ALL, $faq->getAudience());
        self::assertSame(
            FAQAudience::class,
            $this->column(FAQ::class, 'audience')->enumType,
        );
    }

    private function association(string $entity, string $property, string $attribute): object
    {
        $attributes = (new ReflectionProperty($entity, $property))->getAttributes($attribute);
        self::assertCount(1, $attributes);

        return $attributes[0]->newInstance();
    }

    private function column(string $entity, string $property): ORM\Column
    {
        $attributes = (new ReflectionProperty($entity, $property))->getAttributes(ORM\Column::class);
        self::assertCount(1, $attributes);

        return $attributes[0]->newInstance();
    }
}
