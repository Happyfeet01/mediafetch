<?php
namespace OCA\NCDownloader\Db;
use OCA\NCDownloader\Tools\Helper as ToolsHelper;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\IDBConnection;

class Helper
{
    //@var OC\DB\ConnectionAdapter
    private $conn;
    private $table = "mediafetch_info";
    private $prefixedTable;
    public function __construct(?IDBConnection $connection = null)
    {
        $this->conn = $connection ?? \OC::$server->get(IDBConnection::class);
        $this->prefixedTable = $this->conn->getQueryBuilder()->getTableName($this->table);
    }

    public function insert($insert)
    {
        return (bool) $this->conn->insertIfNotExist('*PREFIX*' . $this->table, $insert, [
            'gid',
        ]);
    }

    public function getAll()
    {
        $queryBuilder = $this->conn->getQueryBuilder()
            ->select('filename', 'type', 'gid', 'timestamp', 'status')
            ->from($this->table)
            ->executeQuery();
        return $queryBuilder->fetchAllAssociative();
    }

    public function getTableName(): string
    {
        return $this->conn->getQueryBuilder()->getTableName($this->table);
    }

    public function getByUid($uid)
    {
        $queryBuilder = $this->conn->getQueryBuilder()
            ->select('*')
            ->from($this->table)
            ->where('uid = :uid');
        $queryBuilder->setParameter('uid', $uid, IQueryBuilder::PARAM_STR);
        $result = $queryBuilder->executeQuery();
        return $result->fetchAllAssociative();
    }

    public function getAria2Rows(): array
    {
        $queryBuilder = $this->conn->getQueryBuilder()
            ->select('uid', 'gid', 'filename', 'data')
            ->from($this->table)
            ->where('type = :type')
            ->orderBy('id', 'DESC');
        $queryBuilder->setParameter('type', ToolsHelper::DOWNLOADTYPE['ARIA2'], IQueryBuilder::PARAM_INT);
        $result = $queryBuilder->executeQuery();
        return $result->fetchAllAssociative();
    }

    public function getUidByGid($gid)
    {
        $queryBuilder = $this->conn->getQueryBuilder()
            ->select('uid')
            ->from($this->table)
            ->where('gid = :gid');
        $queryBuilder->setParameter('gid', $gid, IQueryBuilder::PARAM_STR);
        $result = $queryBuilder->executeQuery();
        return $result->fetchOne();
    }

    public function getYtdlByUid($uid)
    {
        $qb = $this->conn->getQueryBuilder()
            ->select('*')
            ->from($this->table)
            ->where('uid = :uid')
            ->andWhere('type = :type')
            ->orderBy('id', 'DESC');
        $qb->setParameter('uid', $uid, IQueryBuilder::PARAM_STR);
        $qb->setParameter('type', ToolsHelper::DOWNLOADTYPE['YOUTUBE-DL'], IQueryBuilder::PARAM_INT);
        $result = $qb->executeQuery();
        return $result->fetchAllAssociative();
    }

    public function getRecentByUid(string $uid, int $limit = 8): array
    {
        $qb = $this->conn->getQueryBuilder()
            ->select('gid', 'filename', 'timestamp', 'status', 'data')
            ->from($this->table)
            ->where('uid = :uid')
            ->andWhere('type = :type')
            ->orderBy('timestamp', 'DESC')
            ->setMaxResults(max(1, min(50, $limit)));
        $qb->setParameter('uid', $uid, IQueryBuilder::PARAM_STR);
        $qb->setParameter('type', ToolsHelper::DOWNLOADTYPE['YOUTUBE-DL'], IQueryBuilder::PARAM_INT);

        $rows = $qb->executeQuery()->fetchAllAssociative();
        $recent = [];
        foreach ($rows as $row) {
            $filename = (string) ($row['filename'] ?? '');
            $status = (int) ($row['status'] ?? 0);
            if ($filename === 'Preparing download…'
                && in_array($status, [(int) ToolsHelper::STATUS['COMPLETE'], (int) ToolsHelper::STATUS['ERROR']], true)) {
                continue;
            }
            $extra = isset($row['data']) ? $this->getExtra($row['data']) : [];
            if (!is_array($extra) || empty($extra['link'])) {
                continue;
            }
            $recent[] = [
                'gid' => (string) ($row['gid'] ?? ''),
                'label' => $filename !== '' ? $filename : (string) $extra['link'],
                'link' => (string) $extra['link'],
                'path' => (string) ($extra['path'] ?? ''),
                'profile' => (string) ($extra['profile'] ?? ''),
                'status' => (int) ($row['status'] ?? 0),
                'timestamp' => (int) ($row['timestamp'] ?? 0),
            ];
        }
        return $recent;
    }

    public function getYtdlByUidAndStatus($uid, array $statuses): array
    {
        if ($statuses === []) {
            return [];
        }

        $allowed = array_map('intval', $statuses);
        return array_values(array_filter(
            $this->getYtdlByUid($uid),
            static fn(array $row): bool => in_array((int) ($row['status'] ?? -1), $allowed, true)
        ));
    }

    public function getByGid($gid)
    {
        $queryBuilder = $this->conn->getQueryBuilder()
            ->select('*')
            ->from($this->table)
            ->where('gid = :gid');
        $queryBuilder->setParameter('gid', $gid, IQueryBuilder::PARAM_STR);
        $result = $queryBuilder->executeQuery();
        return $result->fetchAssociative();
    }

    public function save(array $keys, $values = array(), $conditions = array())
    {
        return $this->conn->setValues($this->table, $keys, $values, $conditions);
    }

    public function deleteByGid($gid)
    {
        $qb = $this->conn->getQueryBuilder()
            ->delete($this->table)
            ->where('gid = :gid');
        $qb->setParameter('gid', $gid, IQueryBuilder::PARAM_STR);
        return $qb->executeStatement();
    }

    public function executeUpdate($sql, $values)
    {
        return $this->conn->executeUpdate($sql, $values);
    }

    public function updateStatus($gid, $status = 1)
    {
        $query = $this->conn->getQueryBuilder();
        $query->update($this->table)
            ->set("status", $query->createNamedParameter($status))
            ->where('gid = :gid');
        $query->setParameter('gid', $gid, IQueryBuilder::PARAM_STR);
        return $query->executeStatement();
    }

    public function updateFilename($gid, $filename)
    {
        $query = $this->conn->getQueryBuilder();
        $query->update($this->table)
            ->set("filename", $query->createNamedParameter($filename))
            ->where('gid = :gid')
            ->andWhere('filename = :filename');
        $query->setParameter('gid', $gid, IQueryBuilder::PARAM_STR);
        $query->setParameter('filename', 'unknown', IQueryBuilder::PARAM_STR);
        return $query->executeStatement();
    }

    public function setFilename(string $gid, string $filename): int
    {
        $query = $this->conn->getQueryBuilder();
        $query->update($this->table)
            ->set('filename', $query->createNamedParameter($filename, IQueryBuilder::PARAM_STR))
            ->where($query->expr()->eq('gid', $query->createNamedParameter($gid, IQueryBuilder::PARAM_STR)));
        return $query->executeStatement();
    }

    public function setData(string $gid, string $data): int
    {
        $query = $this->conn->getQueryBuilder();
        $query->update($this->table)
            ->set('data', $query->createNamedParameter($data, IQueryBuilder::PARAM_STR))
            ->where($query->expr()->eq('gid', $query->createNamedParameter($gid, IQueryBuilder::PARAM_STR)));
        return $query->executeStatement();
    }

    public function getDBType(): string
    {
        return \OC::$server->get(\OCP\IConfig::class)->getSystemValue('dbtype', "mysql");
    }

    public function getExtra($data)
    {
        if ($this->getDBType() == "pgsql" && is_resource($data)) {
            if (function_exists("pg_unescape_bytea")) {
                $extra = pg_unescape_bytea(stream_get_contents($data));
            } else {
                $extra = stream_get_contents($data);
            }
            return unserialize($extra);
        }
        return unserialize($data);
    }
}
