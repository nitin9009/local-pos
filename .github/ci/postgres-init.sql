-- CI database for the Pest suite. Run once as the `postgres` superuser.
--
-- Mirrors the cPanel layout found on the host (ADR 0006, ADR 0016):
--   * a NOLOGIN group role NAMED AFTER THE DATABASE owns the database
--     (cPanel's `adaptiv1_pos`);
--   * the owner and runtime users are inheriting members of that group;
--   * PUBLIC loses CONNECT and TEMPORARY on the database (the REVOKE run on the host);
--   * schema `public` stays owned by `postgres` with PostgreSQL 10's defaults.
-- After migrations, CI also grants the group ALL on every object, as cPanel
-- does, and checks that db:privileges:check catches it and db:privileges:enforce
-- removes it (.github/workflows/ci.yml).
-- Throwaway CI credentials only; they match server/phpunit.xml.

CREATE ROLE local_pos_test NOLOGIN;
CREATE ROLE pos_owner LOGIN PASSWORD 'pos_owner_ci' IN ROLE local_pos_test;
CREATE ROLE pos_app LOGIN PASSWORD 'pos_app_ci' IN ROLE local_pos_test;

CREATE DATABASE local_pos_test
    OWNER local_pos_test
    ENCODING 'UTF8'
    LC_COLLATE 'en_US.utf8'
    LC_CTYPE 'en_US.utf8'
    TEMPLATE template0;

REVOKE CONNECT, TEMPORARY ON DATABASE local_pos_test FROM PUBLIC;
