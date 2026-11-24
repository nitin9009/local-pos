-- Validation V5, part 1 (run as pos_owner): indicative cost of row-level
-- security (ADR 0014). Builds two identical tables of 2 tenants x 500,000
-- rows. bench_rls gets exactly the policies TenantSchema creates; bench_plain
-- gets none and is filtered with WHERE tenant_id = ... instead.

\set ON_ERROR_STOP on

CREATE TABLE public.bench_plain (
    id uuid PRIMARY KEY,
    tenant_id uuid NOT NULL,
    name text NOT NULL,
    amount_paise bigint NOT NULL
);

INSERT INTO public.bench_plain (id, tenant_id, name, amount_paise)
SELECT md5(t::text || '-' || g::text)::uuid,
       CASE t WHEN 1 THEN 'aaaaaaaa-0000-7000-8000-000000000001'::uuid
              ELSE 'bbbbbbbb-0000-7000-8000-000000000002'::uuid END,
       'item ' || g,
       g * 100
FROM generate_series(1, 2) AS t, generate_series(1, 500000) AS g;

CREATE TABLE public.bench_rls (LIKE public.bench_plain INCLUDING ALL);
INSERT INTO public.bench_rls SELECT * FROM public.bench_plain;

CREATE UNIQUE INDEX bench_plain_tenant_id_id ON public.bench_plain (tenant_id, id);
CREATE UNIQUE INDEX bench_rls_tenant_id_id ON public.bench_rls (tenant_id, id);
CREATE INDEX bench_plain_tenant_name ON public.bench_plain (tenant_id, name text_pattern_ops);
CREATE INDEX bench_rls_tenant_name ON public.bench_rls (tenant_id, name text_pattern_ops);

-- Same statements as App\Database\TenantSchema::enableRowLevelSecurity().
ALTER TABLE public.bench_rls ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.bench_rls FORCE ROW LEVEL SECURITY;
CREATE POLICY tenant_isolation ON public.bench_rls AS RESTRICTIVE FOR ALL
    USING (tenant_id = (SELECT (NULLIF(pg_catalog.current_setting('app.tenant_id', true), ''))::uuid))
    WITH CHECK (tenant_id = (SELECT (NULLIF(pg_catalog.current_setting('app.tenant_id', true), ''))::uuid));
CREATE POLICY tenant_rows ON public.bench_rls AS PERMISSIVE FOR ALL USING (true) WITH CHECK (true);

GRANT SELECT ON public.bench_plain, public.bench_rls TO pos_app;

ANALYZE public.bench_plain;
ANALYZE public.bench_rls;
