<?php

/**
 * Turns the plugin's transactions into savepoints, so that they do not commit
 * the transaction WP_UnitTestCase rolls back after each test.
 */
trait Escalated_Test_Newsletter_Savepoints
{
    public static function as_savepoint($sql)
    {
        return [
            'START TRANSACTION' => 'SAVEPOINT escalated_test',
            'COMMIT' => 'RELEASE SAVEPOINT escalated_test',
            'ROLLBACK' => 'ROLLBACK TO SAVEPOINT escalated_test',
        ][$sql] ?? $sql;
    }
}
