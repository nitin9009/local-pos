-- Validation V5, part 2 (run as pos_app, the runtime role): runs each query
-- 25 times against both tables, after a warm-up, and reports the medians.
-- Indicative only: a GitHub runner, not the production host.

\set ON_ERROR_STOP on

SELECT pg_catalog.set_config('app.tenant_id', 'aaaaaaaa-0000-7000-8000-000000000001', false);

DO $$
DECLARE
    tenant uuid := 'aaaaaaaa-0000-7000-8000-000000000001';
    probe uuid;
    q record;
    i int;
    t0 timestamptz;
    rls_ms double precision[];
    plain_ms double precision[];
    med_rls double precision;
    med_plain double precision;
    rows_rls bigint;
    rows_plain bigint;
    plan_line text;
BEGIN
    SELECT id INTO probe FROM public.bench_plain WHERE tenant_id = tenant AND name = 'item 250000';

    RAISE NOTICE 'V5 | query | rows | RLS median ms | plain median ms | difference';

    FOR q IN
        SELECT * FROM (VALUES
            ('count of one tenant''s rows',
             'SELECT count(*) FROM public.bench_rls',
             'SELECT count(*) FROM public.bench_plain WHERE tenant_id = $1'),
            ('lookup by primary key',
             'SELECT count(*) FROM public.bench_rls WHERE id = $2',
             'SELECT count(*) FROM public.bench_plain WHERE tenant_id = $1 AND id = $2'),
            ('name prefix search, first 20',
             'SELECT count(*) FROM (SELECT 1 FROM public.bench_rls WHERE name LIKE ''item 1234%'' ORDER BY name LIMIT 20) s',
             'SELECT count(*) FROM (SELECT 1 FROM public.bench_plain WHERE tenant_id = $1 AND name LIKE ''item 1234%'' ORDER BY name LIMIT 20) s'),
            ('sum over one tenant',
             'SELECT sum(amount_paise)::bigint FROM public.bench_rls',
             'SELECT sum(amount_paise)::bigint FROM public.bench_plain WHERE tenant_id = $1')
        ) AS v(label, rls_sql, plain_sql)
    LOOP
        FOR i IN 1..3 LOOP
            EXECUTE q.rls_sql INTO rows_rls USING tenant, probe;
            EXECUTE q.plain_sql INTO rows_plain USING tenant, probe;
        END LOOP;

        rls_ms := '{}';
        plain_ms := '{}';
        FOR i IN 1..25 LOOP
            t0 := clock_timestamp();
            EXECUTE q.rls_sql INTO rows_rls USING tenant, probe;
            rls_ms := rls_ms || (extract(epoch FROM clock_timestamp() - t0) * 1000)::double precision;

            t0 := clock_timestamp();
            EXECUTE q.plain_sql INTO rows_plain USING tenant, probe;
            plain_ms := plain_ms || (extract(epoch FROM clock_timestamp() - t0) * 1000)::double precision;
        END LOOP;

        IF rows_rls IS DISTINCT FROM rows_plain THEN
            RAISE EXCEPTION 'V5: % returned % with RLS but % without', q.label, rows_rls, rows_plain;
        END IF;

        SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY x) INTO med_rls FROM unnest(rls_ms) AS x;
        SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY x) INTO med_plain FROM unnest(plain_ms) AS x;

        FOR plan_line IN EXECUTE 'EXPLAIN ' || q.rls_sql USING tenant, probe LOOP
            RAISE NOTICE 'PLAN | % | %', q.label, plan_line;
        END LOOP;

        RAISE NOTICE 'V5 | % | % | % | % | % %%',
            q.label, rows_rls, round(med_rls::numeric, 3), round(med_plain::numeric, 3),
            round(((med_rls / NULLIF(med_plain, 0)) - 1)::numeric * 100, 1);
    END LOOP;
END
$$;

-- Under row-level security, only LEAKPROOF operators can become index
-- conditions on a protected table. This shows which text comparisons qualify.
SELECT 'LEAKPROOF | ' || p.proname || ' | ' || p.proleakproof AS leakproof
FROM pg_catalog.pg_proc p
WHERE p.proname IN ('uuid_eq', 'texteq', 'textlike', 'text_lt', 'text_ge',
                    'text_pattern_lt', 'text_pattern_ge', 'texticlike')
ORDER BY p.proname;
