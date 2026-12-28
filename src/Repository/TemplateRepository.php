<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Template;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\NoResultException;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<Template> */
class TemplateRepository extends ServiceEntityRepository
{
    /** Towns of the made-up senders in the templates of TemplatesService::EXAMPLES_BASE_URL */
    private const array SAMPLE_TOWNS = ['Musterhause', 'Hotelhausen'];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, Template::class);
    }

    public function findAll(): array
    {
        return $this
            ->createQueryBuilder('t')
            ->select('t', 'tt')
            ->leftJoin('t.templateType', 'tt')
            ->addOrderBy('tt.name', \SortDirection::Ascending)
            ->addOrderBy('t.name', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * Templates that would still go out with the made-up sender they were delivered with.
     *
     * @return list<Template>
     */
    public function findWithSampleAddress(): array
    {
        $query = $this->createQueryBuilder('t')
            ->where('t.hidden = false')
            ->orderBy('t.name', \SortDirection::Ascending);
        $towns = $query->expr()->orX();
        foreach (self::SAMPLE_TOWNS as $index => $town) {
            $towns->add('t.text LIKE :town'.$index);
            $query->setParameter('town'.$index, '%'.$town.'%');
        }

        return $query->andWhere($towns)->getQuery()->getResult();
    }

    /**
     * @param list<string> $names           Type-name LIKE patterns; empty keeps all visible templates with an assigned type
     * @param bool         $includeVariants False for a selection that names a template whatever the guest's language
     *
     * @return list<\App\Entity\Template>|null Matching templates, or null on NoResultException
     */
    public function loadByTypeName($names, bool $includeVariants = true)
    {
        $q = $this
            ->createQueryBuilder('t')
            ->select('t', 'tt')
            ->join('t.templateType', 'tt')
            ->addOrderBy('t.name', \SortDirection::Ascending);

        $len = count($names);
        for ($i = 0; $i < $len; ++$i) {
            if (0 == $i) {
                $q->where('tt.name LIKE :name'.$i.' ');
            } else {
                $q->orWhere('tt.name LIKE :name'.$i.' ');
            }
            $q->setParameter('name'.$i, $names[$i]);
        }

        // Präfix-Filter
        $q->andWhere('t.hidden = false');
        if (!$includeVariants) {
            $q->andWhere('t.baseTemplate IS NULL');
        }

        $templates = null;
        try {
            $templates = $q->getQuery()->getResult();
        } catch (NoResultException $e) {
        }

        return $templates;
    }
}
