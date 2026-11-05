<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PDOException;
use Throwable;

class BoardRevision
{
    /** Serialize all board writers before reading or modifying their tasks. */
    public function mutate(int $projectId, callable $callback, ?int $expected = null): mixed
    {
        $connection = DB::connection();
        $sqlite = $connection->getDriverName() === 'sqlite';
        $sqliteMove = $expected !== null && $sqlite;
        $pdo = $sqlite ? $connection->getPdo() : null;
        $ownsTransaction = $sqlite && $connection->transactionLevel() === 0 && ! $pdo->inTransaction();
        $previousTimeout = null;
        if ($sqliteMove) {
            $previousTimeout = (int) $connection->selectOne('PRAGMA busy_timeout')->timeout;
            $connection->statement('PRAGMA busy_timeout = 250');
        }

        try {
            return $connection->transaction(function () use ($connection, $projectId, $callback, $expected) {
                $query = $connection->table('projects')->where('id', $projectId);
                if ($expected !== null) {
                    $query->where('board_revision', $expected);
                }
                if ($query->increment('board_revision') !== 1) {
                    throw ValidationException::withMessages(['board_revision' => 'El tablero cambió. Actualízalo e intenta nuevamente.']);
                }

                return $callback();
            });
        } catch (Throwable $exception) {
            // Laravel decrements its counter on a failed commit, but PDO may still hold
            // the transaction open. Never roll back a caller-owned transaction.
            if ($ownsTransaction && $connection->transactionLevel() === 0 && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackException) {
                    $connection->disconnect();
                    $previousTimeout = null;
                    throw $rollbackException;
                }
            }

            // SQLite extended result codes retain the primary code in the low byte.
            $code = $exception instanceof PDOException ? ($exception->errorInfo[1] ?? null) : null;
            if ($sqliteMove && (is_int($code) || (is_string($code) && ctype_digit($code))) && in_array(((int) $code & 0xFF), [5, 6], true)) {
                throw ValidationException::withMessages(['board_revision' => 'El tablero está ocupado. Actualízalo e intenta nuevamente.']);
            }

            throw $exception;
        } finally {
            if ($previousTimeout !== null) {
                $connection->statement('PRAGMA busy_timeout = '.$previousTimeout);
            }
        }
    }
}
