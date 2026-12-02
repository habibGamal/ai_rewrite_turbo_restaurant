<?php

use App\Mcp\Support\AiViews;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;

/**
 * SQLite accepts a view on a missing table, so these tests feed the errors
 * MySQL/MariaDB raise at CREATE VIEW time through a stub connection.
 */
function aiViewsConnectionFailingOn(string $view, string $sqlState, int $code): Connection
{
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('statement')->andReturnUsing(function (string $sql) use ($view, $sqlState, $code) {
        if (str_starts_with($sql, "CREATE VIEW {$view} AS")) {
            $pdo = new PDOException("SQLSTATE[{$sqlState}]: error {$code}");
            $pdo->errorInfo = [$sqlState, $code, 'error'];

            throw new QueryException('mysql', $sql, [], $pdo);
        }

        return true;
    });

    return $connection;
}

it('skips a view whose table a later migration creates', function () {
    expect(AiViews::installAvailable(aiViewsConnectionFailingOn('ai_payment_methods', '42S02', 1146)))
        ->toBe(['ai_payment_methods']);
});

it('skips a view that reads a column a later migration adds', function () {
    expect(AiViews::installAvailable(aiViewsConnectionFailingOn('ai_sales_points', '42S22', 1054)))
        ->toBe(['ai_sales_points']);
});

it('creates every view when the schema is complete', function () {
    expect(AiViews::installAvailable(aiViewsConnectionFailingOn('none', '42S02', 1146)))->toBe([]);
});

it('still fails on other database errors', function () {
    AiViews::installAvailable(aiViewsConnectionFailingOn('ai_orders', '42000', 1142));
})->throws(QueryException::class);
