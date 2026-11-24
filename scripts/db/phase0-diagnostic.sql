-- Local POS: Phase 0 database diagnostic (host check H4)
--
-- READ-ONLY. Every statement is a SELECT or SHOW, and the session is set to
-- read-only first, so nothing can be changed even by mistake.
--
-- Run on the server (cPanel Terminal), once as each database user:
--   psql -h 127.0.0.200 -p 5432 -d adaptiv1_pos -U adaptiv1_posapp -f phase0-diagnostic.sql
--   psql -h 127.0.0.200 -p 5432 -d adaptiv1_pos -U adaptiv1_posown -f phase0-diagnostic.sql
-- psql asks for the password. The output contains no passwords and is safe to share.

SET SESSION CHARACTERISTICS AS TRANSACTION READ ONLY;
\pset pager off

\echo '== 1. Server version'
SELECT version();
SHOW server_version_num;

\echo '== 2. Who am I'
SELECT current_user, session_user, current_database();

\echo '== 3. Role attributes (superuser and bypassrls must both be false)'
SELECT rolname, rolsuper, rolbypassrls, rolinherit, rolcreaterole, rolcreatedb, rolcanlogin
FROM pg_roles
WHERE rolname = current_user OR rolname LIKE 'adaptiv1%'
ORDER BY rolname;

\echo '== 4. Role memberships (expected: none between the POS users and an owning role)'
SELECT r.rolname AS granted_role, m.rolname AS member, am.admin_option
FROM pg_auth_members am
JOIN pg_roles r ON r.oid = am.roleid
JOIN pg_roles m ON m.oid = am.member
WHERE r.rolname LIKE 'adaptiv1%' OR m.rolname LIKE 'adaptiv1%'
ORDER BY 1, 2;

\echo '== 5. Database owner, encoding and access list (encoding must be UTF8 for Hindi)'
SELECT d.datname,
       pg_get_userbyid(d.datdba) AS owner,
       pg_encoding_to_char(d.encoding) AS encoding,
       d.datcollate,
       d.datctype,
       d.datacl
FROM pg_database d
WHERE d.datname = current_database();

\echo '== 6. Schema "public": owner and access list'
SELECT n.nspname, pg_get_userbyid(n.nspowner) AS owner, n.nspacl
FROM pg_namespace n
WHERE n.nspname = 'public';

\echo '== 7. What the current user may do'
SELECT has_database_privilege(current_database(), 'CREATE') AS can_create_schemas,
       has_database_privilege(current_database(), 'TEMP') AS can_create_temp_tables,
       has_schema_privilege('public', 'CREATE') AS can_create_in_public,
       has_schema_privilege('public', 'USAGE') AS can_use_public;

\echo '== 8. Extensions already installed'
SELECT extname, extversion, pg_get_userbyid(extowner) AS owner
FROM pg_extension
ORDER BY extname;

\echo '== 9. Extensions available on the server (installing them needs superuser on PG 10)'
SELECT name, default_version, installed_version
FROM pg_available_extensions
WHERE name IN ('pg_trgm', 'pgcrypto', 'uuid-ossp', 'btree_gin', 'btree_gist', 'unaccent')
ORDER BY name;

\echo '== 10. Existing tables in public, by owner (expected: none yet)'
SELECT tableowner, count(*) AS tables
FROM pg_tables
WHERE schemaname = 'public'
GROUP BY tableowner;

\echo '== 11. Server settings that affect the design'
SELECT name, setting, unit
FROM pg_settings
WHERE name IN (
    'max_connections',
    'superuser_reserved_connections',
    'statement_timeout',
    'idle_in_transaction_session_timeout',
    'default_transaction_isolation',
    'row_security',
    'timezone',
    'server_encoding',
    'ssl',
    'shared_buffers',
    'work_mem'
)
ORDER BY name;

\echo '== 12. Connection limit per role (-1 means no limit)'
SELECT rolname, rolconnlimit
FROM pg_roles
WHERE rolname LIKE 'adaptiv1%'
ORDER BY rolname;

\echo '== Done. Nothing was changed.'
