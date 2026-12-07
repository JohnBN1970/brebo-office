<?php
declare(strict_types=1);

final class OfficeReportTestDatabase
{
    public static function name():string
    {
        $name=getenv('OFFICE_REPORT_TEST_DB_NAME');

        if ($name===false || $name==='') {
            $name='brebo_report_studio_dev_20261207';
        }

        if (!preg_match(
            '/^brebo_report_studio_(dev|ci)_[a-zA-Z0-9_]+$/D',
            $name
        )) {
            throw new RuntimeException(
                'UNSAFE_REPORT_TEST_DATABASE'
            );
        }

        return $name;
    }

    public static function connect():PDO
    {
        $name=self::name();

        $host=getenv('OFFICE_REPORT_TEST_DB_HOST');
        $user=getenv('OFFICE_REPORT_TEST_DB_USER');
        $password=getenv('OFFICE_REPORT_TEST_DB_PASSWORD');

        if ($host!==false && $host!=='') {
            if (!in_array(
                $host,['127.0.0.1','localhost'],true
            )) {
                throw new RuntimeException(
                    'UNSAFE_REPORT_TEST_HOST'
                );
            }

            $dsn='mysql:host='.$host
                .';dbname='.$name
                .';charset=utf8mb4';

            if ($user===false || $user==='') {
                throw new RuntimeException(
                    'TEST_DATABASE_USER_REQUIRED'
                );
            }
        } else {
            $dsn='mysql:unix_socket=/run/mysqld/mysqld.sock'
                .';dbname='.$name
                .';charset=utf8mb4';

            $user=$user===false?'root':$user;
        }

        $pdo=new PDO(
            $dsn,
            $user,
            $password===false?'':$password,
            [
                PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_EMULATE_PREPARES=>false
            ]
        );

        if ($pdo->query('SELECT DATABASE()')->fetchColumn()
            !==$name) {
            throw new RuntimeException(
                'REPORT_TEST_DATABASE_MISMATCH'
            );
        }

        return $pdo;
    }
}
