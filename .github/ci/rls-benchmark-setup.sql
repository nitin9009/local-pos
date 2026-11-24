-- Validation V5, part 1 (run as pos_owner): indicative cost of row-level
-- security (ADR 0014). Two scenarios of 1,000,000 rows each:
--   two  - 2 tenants x 500,000 rows: the worst case, one tenant is half the table;
--   many - 100 tenants x 10,000 rows: closer to production, one tenant is 1%.
-- For each, bench_<scenario>_rls gets exactly the policies TenantSchema
-- creates, and bench_<scenario>_plain gets none and is filtered with
-- WHERE tenant_id = ... instead.

\set ON_ERROR_STOP on

DO $$
DECLARE
    s record;
    expr text := '(SELECT (NULLIF(pg_catalog.current_setting(''app.tenant_id'', true), ''''))::uuid)';
BEGIN
    FOR s IN SELECT * FROM (VALUES ('two', 2, 500000), ('many', 100, 10000)) AS v(name, tenants, per_tenant)
    LOOP
        EXECUTE format(
            'CREATE TABLE public.%I (id uuid PRIMARY KEY, tenant_id uuid NOT NULL, name text NOT NULL, amount_paise bigint NOT NULL)',
            'bench_' || s.name || '_plain');
        EXECUTE format(
            'INSERT INTO public.%I (id, tenant_id, name, amount_paise)
             SELECT md5(%L || t || ''-'' || g)::uuid, md5(''tenant-'' || t)::uuid, ''item '' || g, g * 100
             FROM generate_series(1, %s) AS t, generate_series(1, %s) AS g',
            'bench_' || s.name || '_plain', s.name, s.tenants, s.per_tenant);
        EXECUTE format('CREATE TABLE public.%I (LIKE public.%I INCLUDING ALL)',
            'bench_' || s.name || '_rls', 'bench_' || s.name || '_plain');
        EXECUTE format('INSERT INTO public.%I SELECT * FROM public.%I',
            'bench_' || s.name || '_rls', 'bench_' || s.name || '_plain');

        EXECUTE format('CREATE UNIQUE INDEX ON public.%I (tenant_id, id)', 'bench_' || s.name || '_plain');
        EXECUTE format('CREATE UNIQUE INDEX ON public.%I (tenant_id, id)', 'bench_' || s.name || '_rls');
        EXECUTE format('CREATE INDEX ON public.%I (tenant_id, name text_pattern_ops)', 'bench_' || s.name || '_plain');
        EXECUTE format('CREATE INDEX ON public.%I (tenant_id, name text_pattern_ops)', 'bench_' || s.name || '_rls');

        -- Same statements as App\Database\TenantSchema::enableRowLevelSecurity().
        EXECUTE format('ALTER TABLE public.%I ENABLE ROW LEVEL SECURITY', 'bench_' || s.name || '_rls');
        EXECUTE format('ALTER TABLE public.%I FORCE ROW LEVEL SECURITY', 'bench_' || s.name || '_rls');
        EXECUTE format(
            'CREATE POLICY tenant_isolation ON public.%I AS RESTRICTIVE FOR ALL USING (tenant_id = %s) WITH CHECK (tenant_id = %s)',
            'bench_' || s.name || '_rls', expr, expr);
        EXECUTE format(
            'CREATE POLICY tenant_rows ON public.%I AS PERMISSIVE FOR ALL USING (true) WITH CHECK (true)',
            'bench_' || s.name || '_rls');

        EXECUTE format('GRANT SELECT ON public.%I, public.%I TO pos_app',
            'bench_' || s.name || '_plain', 'bench_' || s.name || '_rls');
        EXECUTE format('ANALYZE public.%I', 'bench_' || s.name || '_plain');
        EXECUTE format('ANALYZE public.%I', 'bench_' || s.name || '_rls');
    END LOOP;
END
$$;
