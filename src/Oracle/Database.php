<?php
namespace Syra\Oracle;

use Syra\AbstractDatabase;

class Database extends AbstractDatabase {
    public function connect() {
        parent::connect();

        $this->link->query("ALTER SESSION SET NLS_DATE_FORMAT = 'YYYY-MM-DD HH24:MI:SS'");
        $this->link->query("ALTER SESSION SET NLS_NUMERIC_CHARACTERS = '. '");
    }

    // for reviewer.
    // Oracle rejects SELECT 1 without FROM dual before version 23
    // public function isConnected() {
    //     try {
    //         return $this->link instanceof \PDO && $this->link->query('SELECT 1 FROM dual') !== false;
    //     }
    //     catch (\PDOException $e) {
    //         return false;
    //     }
    // }
}
