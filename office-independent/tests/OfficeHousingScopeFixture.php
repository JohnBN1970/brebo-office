<?php
declare(strict_types=1);

/** Fictitious shared-identity data for both SQLite service and real MariaDB HTTP tests. */
final class OfficeHousingScopeFixture
{
    public static function create(PDO $db): array
    {
        $auto = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
            ? 'INTEGER PRIMARY KEY AUTO_INCREMENT' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
        $schemas = [
            'office_operator_accounts' => 'id VARCHAR(128) PRIMARY KEY, active INTEGER, can_edit_crm INTEGER',
            'office_operator_sessions' => 'token_hash CHAR(64) PRIMARY KEY, operator_id VARCHAR(128), expires_at DATETIME, revoked_at DATETIME NULL',
            'office_projects' => 'id INTEGER PRIMARY KEY, code VARCHAR(32), title VARCHAR(255), status VARCHAR(32)',
            'office_project_memberships' => 'project_id INTEGER, operator_id VARCHAR(128), permission VARCHAR(16)',
            'office_buildings' => 'id INTEGER PRIMARY KEY, building_name VARCHAR(255), street_address VARCHAR(255), postal_code VARCHAR(16), city VARCHAR(100), active INTEGER',
            'office_project_buildings' => 'project_id INTEGER, building_id INTEGER',
            'office_housing_types' => 'id INTEGER PRIMARY KEY, building_id INTEGER, code VARCHAR(100), name VARCHAR(255)',
            'office_project_housing_types' => 'project_id INTEGER, building_id INTEGER, housing_type_id INTEGER, dwelling_count INTEGER',
            'office_project_calculation_scopes' => 'id '.$auto.', project_id INTEGER, building_id INTEGER, housing_type_id INTEGER, scope_kind VARCHAR(40), scope_label VARCHAR(255), calc_calculation_id INTEGER NULL',
            'office_scope_quantity_lines' => 'id INTEGER PRIMARY KEY, scope_id INTEGER, line_code VARCHAR(100), description VARCHAR(255), unit VARCHAR(30), quantity_per_dwelling DECIMAL(18,4), unit_price_ex_vat DECIMAL(18,2)',
            'office_building_audit_events' => 'id '.$auto.', building_id INTEGER, operator_id INTEGER, event_type VARCHAR(24), context_type VARCHAR(24), context_id INTEGER, before_json TEXT NULL, after_json TEXT NULL',
            'office_calc_calculations' => 'id INTEGER PRIMARY KEY, project_id INTEGER NULL',
            'office_calc_project_access' => 'calculation_id INTEGER, project_id INTEGER, operator_id INTEGER, permission VARCHAR(16)',
            'calculations' => 'id INTEGER PRIMARY KEY, office_calculation_id INTEGER UNIQUE, office_project_id INTEGER, status VARCHAR(24)',
            'calculation_versions' => 'id INTEGER PRIMARY KEY, calculation_id INTEGER, direct_cost DECIMAL(22,8), sales_price DECIMAL(22,8), status VARCHAR(24)',
            'calculation_lines' => 'id INTEGER PRIMARY KEY, version_id INTEGER, quantity DECIMAL(18,4), material_unit_cost DECIMAL(18,4), source_details TEXT',
        ];
        foreach ($schemas as $name => $columns) $db->exec('CREATE TABLE '.$name.' ('.$columns.')');
        $db->exec("INSERT INTO office_operator_accounts VALUES ('17',1,1),('18',1,0),('19',1,1),('20',0,1),('21',1,1),('017',1,1),('17x',1,1)");
        $db->exec("INSERT INTO office_projects VALUES (1,'FICT-1','Fictief woningproject','active'),(2,'FICT-2','Ander project','active')");
        $db->exec("INSERT INTO office_project_memberships VALUES (1,'17','manage'),(1,'18','read'),(2,'19','manage'),(1,'20','manage'),(1,'21','manage')");
        $db->exec("INSERT INTO office_buildings VALUES (100,'Blok A','Teststraat 1','1234 AB','Testplaats',1),(101,'Blok B','Teststraat 2','1234 AB','Testplaats',1),(102,'Inactief blok','Teststraat 3','1234 AB','Testplaats',0),(200,'Ander gebouw','Andere straat 1','1234 AB','Testplaats',1)");
        $db->exec('INSERT INTO office_project_buildings VALUES (1,100),(1,101),(1,102),(2,200)');
        $db->exec("INSERT INTO office_housing_types VALUES (1001,100,'A','Woning <A>'),(1002,100,'B','Woning B'),(1011,101,'A','Woning A'),(1021,102,'Z','Inactief type'),(2001,200,'X','Ander woningtype')");
        $db->exec('INSERT INTO office_project_housing_types VALUES (1,100,1001,8),(1,100,1002,0),(1,101,1011,2),(1,102,1021,4),(2,200,2001,99)');
        $db->exec('INSERT INTO office_calc_calculations VALUES (9001,1),(9002,1),(9003,1),(9004,2),(9005,NULL),(9006,1)');
        $db->exec("INSERT INTO office_calc_project_access VALUES (9001,1,17,'manage'),(9002,1,17,'manage'),(9003,1,17,'read'),(9004,2,19,'manage'),(9006,1,17,'manage')");
        // Local Calc IDs intentionally differ from the canonical Office IDs.
        $db->exec("INSERT INTO calculations VALUES (41,9001,1,'draft'),(42,9002,1,'draft'),(43,9003,1,'draft'),(44,9004,2,'draft'),(45,9005,NULL,'draft'),(46,9006,1,'draft')");
        $db->exec("INSERT INTO calculation_versions VALUES (61,41,12.34567890,20.12345678,'draft'),(62,42,99.99999999,124.99999999,'draft')");
        $db->exec("INSERT INTO calculation_lines VALUES (71,61,1.2500,9.8765,'{\"source\":\"fictitious-snapshot\"}'),(72,62,2.0000,49.9999,'{}')");
        return array_keys($schemas);
    }

    public static function financialSnapshot(PDO $db): array
    {
        $result = [];
        foreach (['office_calc_calculations','office_calc_project_access','calculations','calculation_versions','calculation_lines','office_scope_quantity_lines','office_project_housing_types'] as $name) {
            $result[$name] = $db->query('SELECT * FROM '.$name)->fetchAll(PDO::FETCH_ASSOC);
        }
        return $result;
    }
}
