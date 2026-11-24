-- CI database for the Pest suite. Run once as the `postgres` superuser.
--
-- Mirrors the layout found on the cPanel host in check H4 (ADR 0006):
--   * a NOLOGIN group role owns the database (cPanel's `adaptiv1_pos`),
--   * the owner and runtime users are inheriting members of that group,
--   * PUBLIC loses CONNECT and TEMPORARY on the database (the REVOKE run on the host),
--   * schema `public` stays owned by `postgres` with PostgreSQL 10's defaults.
-- Throwaway CI credentials only; they match server/phpunit.xml.

CREATE ROLE pos_group NOLOGIN;
CREATE ROLE pos_owner LOGIN PASSWORD 'pos_owner_ci' IN ROLE pos_group;
CREATE ROLE pos_app LOGIN PASSWORD 'pos_app_ci' IN ROLE pos_group;

CREATE DATABASE local_pos_test
    OWNER pos_group
    ENCODING 'UTF8'
    LC_COLLATE 'en_US.utf8'
    LC_CTYPE 'en_US.utf8'
    TEMPLATE template0;

REVOKE CONNECT, TEMPORARY ON DATABASE local_pos_test FROM PUBLIC;
