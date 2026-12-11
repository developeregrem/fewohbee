<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'special_days')]
class SpecialDays
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'special_days_id', type: 'integer')]
    private $id;
    #[ORM\Column(type: 'time_immutable')]
    private ?\DateTimeImmutable $start = null;
    #[ORM\Column(type: 'time_immutable')]
    private ?\DateTimeImmutable $end = null;
    #[ORM\Column(type: 'string', length: 45)]
    private $name;
}
