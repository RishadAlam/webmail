<?php

namespace App\Database;

use Illuminate\Database\MySqlConnection;
use Illuminate\Database\Schema\Grammars\MySqlGrammar;
use Illuminate\Support\Fluent;

/**
 * MySQL's native JSON type re-sorts object keys, which changes the bytes of
 * checksummed payloads such as the recipient directory. Store JSON as text in
 * its written order, as MariaDB does; JSON_CONTAINS still parses it.
 */
class TextJsonMySqlConnection extends MySqlConnection
{
    protected function getDefaultSchemaGrammar()
    {
        return new class($this) extends MySqlGrammar
        {
            /** @param  Fluent<string, mixed>  $column */
            protected function typeJson(Fluent $column)
            {
                return 'longtext';
            }

            /** @param  Fluent<string, mixed>  $column */
            protected function typeJsonb(Fluent $column)
            {
                return 'longtext';
            }
        };
    }
}
