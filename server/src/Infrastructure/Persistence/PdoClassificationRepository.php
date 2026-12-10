<?php

namespace Zieren\WYT\Infrastructure\Persistence;

use Zieren\WYT\Domain\Service\TitleMatcher;
use Zieren\WYT\Domain\Entity\Classification;
use Zieren\WYT\Domain\Repository\ClassificationRepositoryInterface;

class PdoClassificationRepository implements ClassificationRepositoryInterface
{
    public function __construct(
        private readonly Connection $connection
    ) {
    }

    public function save(Classification $classification): int
    {
        if ($classification->kind === Classification::KIND_TITLE) {
            $this->validateRegex($classification->regex);
        }
        $this->connection->insert('classification', [
            'class_id' => $classification->classId,
            'priority' => $classification->priority,
            're' => $classification->regex,
            'kind' => $classification->kind,
        ]);
        return $this->connection->insertId();
    }

    public function delete(int $id): void
    {
        $this->connection->delete('classification', 'id = %i', $id);
    }

    public function update(Classification $classification): void
    {
        $this->validateRegex($classification->regex);
        $this->connection->update(
            'classification',
            ['class_id' => $classification->classId, 'priority' => $classification->priority, 're' => $classification->regex],
            'id = %s',
            $classification->id
        );
    }

    public function findBestMatch(string $title, ?string $host = null): ?Classification
    {
        // A listed site beats every title pattern, and the longest listed site beats a shorter one.
        $host = strtolower((string) $host);
        $site = $this->connection->queryFirstRow(
            'SELECT classification.id, class_id, priority, re, kind FROM classification '
            . 'JOIN classes ON classification.class_id = classes.id '
            . 'WHERE kind = \'site\' AND (%s = re OR RIGHT(%s, CHAR_LENGTH(re) + 1) = CONCAT(\'.\', re)) '
            . 'ORDER BY CHAR_LENGTH(re) DESC LIMIT 1',
            $host,
            $host
        );
        if ($site) {
            return self::fromRow($site);
        }
        $patterns = $this->connection->query(
            'SELECT classification.id, class_id, priority, re, kind FROM classification '
            . 'JOIN classes ON classification.class_id = classes.id '
            . 'WHERE kind <> \'site\' ORDER BY priority DESC, classification.id'
        );
        foreach ($patterns as $row) {
            if (TitleMatcher::matches((string) $row['re'], $title)) {
                return self::fromRow($row);
            }
        }
        return null;
    }

    public function findSite(string $host): ?Classification
    {
        $row = $this->connection->queryFirstRow(
            'SELECT id, class_id, priority, re, kind FROM classification WHERE kind = \'site\' AND re = %s',
            $host
        );
        return $row ? self::fromRow($row) : null;
    }

    /** @param array<string, mixed> $row */
    private static function fromRow(array $row): Classification
    {
        return new Classification(
            (int) $row['id'],
            (int) $row['class_id'],
            (int) $row['priority'],
            (string) $row['re'],
            (string) $row['kind']
        );
    }

    public function findByClassId(int $classId): array
    {
        $rows = $this->connection->query(
            'SELECT id, class_id, priority, re, kind FROM classification WHERE class_id = %i ORDER BY priority DESC',
            $classId
        );
        return array_map(self::fromRow(...), $rows);
    }

    public function findById(int $id): ?Classification
    {
        $row = $this->connection->queryFirstRow(
            'SELECT id, class_id, priority, re, kind FROM classification WHERE id = %i',
            $id
        );
        return $row ? self::fromRow($row) : null;
    }

    public function findAll(): array
    {
        $result = [];
        foreach ($this->allRows() as $row) {
            $result[(int) $row['id']] = self::fromRow($row);
        }
        return $result;
    }

    public function findAllGroupedByClassId(): array
    {
        $result = [];
        foreach ($this->allRows() as $row) {
            $result[(int) $row['class_id']][] = self::fromRow($row);
        }
        return $result;
    }

    /** @return array<int, array<string, mixed>> */
    private function allRows(): array
    {
        return $this->connection->query(
            'SELECT id, class_id, priority, re, kind FROM classification ORDER BY class_id, priority DESC, re'
        );
    }

    private function validateRegex(string $regex): void
    {
        TitleMatcher::assertValid($regex);
    }
}
