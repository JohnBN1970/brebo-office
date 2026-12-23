-- CompanyControl personnel handbook roles
-- Existing roles and assignments remain unchanged.

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_001','Directie',200,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_001');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_002','Senior Projectleider',210,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_002');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_003','Senior Uitvoerder',220,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_003');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_004','Senior Werkvoorbereider',230,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_004');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_005','Calculator / Inkoper',240,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_005');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_006','KAM / Kwaliteitsmanager',250,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_006');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_007','Controller',260,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_007');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_008','Administrateur',270,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_008');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_009','Directiesecretaresse',280,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_009');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_010','Planner / Capaciteitscoördinator',290,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_010');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_011','Contract- en Documentcontroller',300,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_011');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_012','Service- en Garantiecoördinator',310,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_012');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_013','Omgevings- en Bewonerscoördinator',320,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_013');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_014','Kennis- en Procesbeheerder',330,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_014');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_015','BREBO Virtuele Staf',340,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_015');

INSERT INTO office_personnel_roles (code,label,sort_order,active)
SELECT 'rl_016','Bedrijfsjurist / Juridisch Adviseur',350,1
WHERE NOT EXISTS (SELECT 1 FROM office_personnel_roles WHERE code='rl_016');

