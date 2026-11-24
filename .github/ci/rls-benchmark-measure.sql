-- Validation V5, part 2 (run as pos_app, the runtime role): for each
-- scenario, runs each query 25 times against both tables, after a warm-up,
-- reports the medians, and prints the plan used with RLS.
-- Indicative only: a GitHub runner, not the production host.

\set ON_ERROR_STOP on

DO $$
DECLARE
    s record;
    q record;
    tenant uuid := md5('tenant-1')::uuid;
    probe uuid;
    i int;
    t0 timestamptz;
    rls_sql text;
    plain_sql text;
    rls_ms double precision[];
    plain_ms double precision[];
    med_rls double precision;
    med_plain double precision;
    rows_rls bigint;
    rows_plain bigint;
    plan_line text;
BEGIN
    PERFORM pg_catalog.set_config('app.tenant_id', tenant::text, false);
    RAISE NOTICE 'V5 | scenario | query | rows | RLS median ms | plain median ms | difference';

    FOR s IN SELECT * FROM (VALUES ('two', '2 x 500k'), ('many', '100 x 10k')) AS v(name, label)
    LOOP
        EXECUTE format('SELECT id FROM public.%I WHERE tenant_id = $1 AND name = ''item 5000''', 'bench_' || s.name || '_plain')
            INTO probe USING tenant;

        FOR q IN
            SELECT * FROM (VALUES
                ('count of one tenant''s rows',
                 'SELECT count(*) FROM public.%I',
                 'SELECT count(*) FROM public.%I WHERE tenant_id = $1'),
                ('lookup by primary key',
                 'SELECT count(*) FROM public.%I WHERE id = $2',
                 'SELECT count(*) FROM public.%I WHERE tenant_id = $1 AND id = $2'),
                ('exact name (texteq)',
                 'SELECT count(*) FROM public.%I WHERE name = ''item 1234''',
                 'SELECT count(*) FROM public.%I WHERE tenant_id = $1 AND name = ''item 1234'''),
                ('name prefix search, first 20',
                 'SELECT count(*) FROM (SELECT 1 FROM public.%I WHERE name LIKE ''item 1234%%'' ORDER BY name LIMIT 20) s',
                 'SELECT count(*) FROM (SELECT 1 FROM public.%I WHERE tenant_id = $1 AND name LIKE ''item 1234%%'' ORDER BY name LIMIT 20) s'),
                ('sum over one tenant',
                 'SELECT sum(amount_paise)::bigint FROM public.%I',
                 'SELECT sum(amount_paise)::bigint FROM public.%I WHERE tenant_id = $1')
            ) AS v(label, rls_template, plain_template)
        LOOP
            rls_sql := format(q.rls_template, 'bench_' || s.name || '_rls');
            plain_sql := format(q.plain_template, 'bench_' || s.name || '_plain');

            FOR i IN 1..3 LOOP
                EXECUTE rls_sql INTO rows_rls USING tenant, probe;
                EXECUTE plain_sql INTO rows_plain USING tenant, probe;
            END LOOP;

            rls_ms := '{}';
            plain_ms := '{}';
            FOR i IN 1..25 LOOP
                t0 := clock_timestamp();
                EXECUTE rls_sql INTO rows_rls USING tenant, probe;
                rls_ms := rls_ms || (extract(epoch FROM clock_timestamp() - t0) * 1000)::double precision;

                t0 := clock_timestamp();
                EXECUTE plain_sql INTO rows_plain USING tenant, probe;
                plain_ms := plain_ms || (extract(epoch FROM clock_timestamp() - t0) * 1000)::double precision;
            END LOOP;

            IF rows_rls IS DISTINCT FROM rows_plain THEN
                RAISE EXCEPTION 'V5: % / % returned % with RLS but % without', s.label, q.label, rows_rls, rows_plain;
            END IF;

            SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY x) INTO med_rls FROM unnest(rls_ms) AS x;
            SELECT percentile_cont(0.5) WITHIN GROUP (ORDER BY x) INTO med_plain FROM unnest(plain_ms) AS x;

            FOR plan_line IN EXECUTE 'EXPLAIN ' || rls_sql USING tenant, probe LOOP
                RAISE NOTICE 'PLAN | % | % | %', s.label, q.label, plan_line;
            END LOOP;

            RAISE NOTICE 'V5 | % | % | % | % | % | % %%',
                s.label, q.label, rows_rls, round(med_rls::numeric, 3), round(med_plain::numeric, 3),
                round(((med_rls / NULLIF(med_plain, 0)) - 1)::numeric * 100, 1);
        END LOOP;
    END LOOP;
END
$$;

-- Under row-level security, only LEAKPROOF operators can become index
-- conditions on a protected table. Which comparisons qualify on PostgreSQL 10?
SELECT 'LEAKPROOF | ' || p.proname || ' | ' || p.proleakproof AS leakproof
FROM pg_catalog.pg_proc p
WHERE p.proname IN ('uuid_eq', 'texteq', 'textlike', 'texticlike', 'text_lt', 'text_ge',
                    'text_pattern_lt', 'text_pattern_ge', 'int4lt', 'int8lt', 'int8ge',
                    'numeric_lt', 'date_lt', 'date_ge', 'timestamptz_lt', 'timestamptz_ge',
                    'bpchareq', 'ts_match_vq')
ORDER BY p.proname;
