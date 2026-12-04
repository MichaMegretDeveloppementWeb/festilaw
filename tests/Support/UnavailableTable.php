<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * Panne de base simulee sur une table, sans toucher a sa structure (decision de Micha du 04/12/2026, suite sous
 * MySQL). Renommer ou supprimer une table valide sous MySQL la transaction qui isole chaque test, et ses donnees
 * restaient pour les tests suivants. Ici, toute requete qui vise la table echoue avant de partir, avec l'erreur
 * « table absente » que MySQL leverait : le code teste recoit ce qu'il recevrait en vrai.
 */
final class UnavailableTable
{
    /** @var list<string> */
    private static array $tables = [];

    /** Les requetes qui visent ces tables echouent jusqu'a restore(), ou jusqu'a la fin du test. */
    public static function make(string ...$tables): void
    {
        if (self::$tables === []) {
            DB::connection()->beforeExecuting(static function (string $query, array $bindings, Connection $connection): void {
                self::failIfItTargetsAnUnavailableTable($query, $bindings, $connection);
            });
        }

        self::$tables = array_values(array_unique([...self::$tables, ...$tables]));
    }

    /** Les tables redeviennent disponibles. Appele aussi a la fin de chaque test (Tests\TestCase). */
    public static function restore(): void
    {
        self::$tables = [];
    }

    /**
     * @param  array<int|string, mixed>  $bindings
     */
    private static function failIfItTargetsAnUnavailableTable(string $query, array $bindings, Connection $connection): void
    {
        foreach (self::$tables as $table) {
            if (preg_match('/[`"]'.preg_quote($table, '/').'[`"]/', $query) === 1) {
                $cause = new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table '{$table}' doesn't exist");
                $cause->errorInfo = ['42S02', 1146, "Table '{$table}' doesn't exist"];

                throw new QueryException($connection->getName(), $query, $bindings, $cause);
            }
        }
    }
}
