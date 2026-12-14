<?php

namespace App\Services;

use App\Models\HostingDatabase;

/**
 * Provisioning database MySQL panel (create/drop) — satu implementasi
 * untuk controller admin dan user (sebelumnya diduplikasi dengan
 * perbedaan halus, termasuk password lama yang tidak didekripsi di
 * jalur user).
 */
class DatabaseProvisioningService
{
    private function pdo(): \PDO
    {
        $rootPass = config('services.panel_mysql.root_password');
        $mysqlHost = config('services.panel_mysql.host');

        $pdo = new \PDO("mysql:host={$mysqlHost};port=3306", 'root', $rootPass);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        return $pdo;
    }

    /**
     * Buat database + user MySQL dan beri grant.
     *
     * @throws \PDOException
     */
    public function createMysqlDatabase(string $dbName, string $username, string $plainPassword): void
    {
        if (app()->environment('testing')) {
            return;
        }

        $pdo = $this->pdo();
        $quotedPassword = $pdo->quote($plainPassword);

        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$dbName`");
        $pdo->exec("CREATE USER IF NOT EXISTS '$username'@'%' IDENTIFIED BY $quotedPassword");
        $pdo->exec("ALTER USER '$username'@'%' IDENTIFIED BY $quotedPassword");
        $pdo->exec("GRANT ALL PRIVILEGES ON `$dbName`.* TO '$username'@'%'");
        $pdo->exec('FLUSH PRIVILEGES');
    }

    /**
     * Hapus database MySQL; user ikut dihapus bila tidak dipakai database lain.
     *
     * @throws \PDOException
     */
    public function dropMysqlDatabase(HostingDatabase $database): void
    {
        $pdo = $this->pdo();

        $pdo->exec("DROP DATABASE IF EXISTS `$database->db_name`");

        $otherUsingUsername = HostingDatabase::where('db_username', $database->db_username)
            ->where('id', '!=', $database->id)
            ->exists();

        if (! $otherUsingUsername) {
            $pdo->exec("DROP USER IF EXISTS '$database->db_username'@'%'");
        }

        $pdo->exec('FLUSH PRIVILEGES');
    }
}
