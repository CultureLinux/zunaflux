<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\FeedIncident;
use App\Entity\FeedIncidentOccurrence;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/** @extends ServiceEntityRepository<FeedIncidentOccurrence> */
class FeedIncidentOccurrenceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FeedIncidentOccurrence::class);
    }

    /**
     * Occurrences of each given incident, oldest first.
     *
     * @param list<FeedIncident> $incidents
     *
     * @return array<string, list<FeedIncidentOccurrence>> keyed by incident id (RFC 4122)
     */
    public function historyOf(array $incidents): array
    {
        $history = [];
        foreach ($incidents as $incident) {
            $history[(string) $incident->getId()] = $this->findBy(['incident' => $incident], ['occurredAt' => 'ASC']);
        }

        return $history;
    }
}
