-- Cada publicação do GitHub libera um download por pessoa e avisa o administrador master uma vez.

create table if not exists fln_privado.app_deploy (
  id smallint primary key default 1,
  sha text not null default '',
  constraint app_deploy_unica check (id = 1)
);

insert into fln_privado.app_deploy (id, sha)
values (1, '')
on conflict (id) do nothing;

create table if not exists fln_privado.app_uso (
  quem text primary key,
  sha text not null,
  em timestamptz not null default pg_catalog.now()
);

create or replace function public.fln_app_versao(
  p_segredo text,
  p_quem text,
  p_sha text,
  p_avisar boolean,
  p_base smallint default 1
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  atual text;
  doc jsonb;
  avisos jsonb;
  idv bigint;
  item jsonb;
  ja boolean;
begin
  perform fln_privado.conferir(p_segredo);
  if p_base not in (1, 2)
     or coalesce(p_sha, '') !~ '^[a-f0-9]{7,64}$'
     or coalesce(p_quem, '') !~ '^[am][0-9]{1,8}$' then
    return jsonb_build_object('ok', false);
  end if;

  if coalesce(p_avisar, false) then
    select sha into atual
      from fln_privado.app_deploy
     where id = 1
     for update;
    if atual is distinct from p_sha then
      update fln_privado.app_deploy set sha = p_sha where id = 1;

      select dados into doc
        from fln_privado.estado
       where id = p_base
       for update;
      if doc is not null then
        avisos := coalesce(doc -> 'avisos', '[]'::jsonb);
        if jsonb_typeof(avisos) <> 'array' then
          avisos := '[]'::jsonb;
        end if;
        idv := coalesce((doc #>> '{seq,aviso}')::bigint, 1);
        if idv < 1 then
          idv := 1;
        end if;
        item := jsonb_build_object(
          'id', idv,
          'tipo', 'deploy',
          'titulo', 'Nova versão do sistema',
          'corpo', 'Publicação ' || left(p_sha, 7) || ' está no ar. A atualização aparece nas configurações e no painel do motorista.',
          'url', 'index.php?p=configuracoes',
          'som', true,
          'vibrar', true,
          'em', to_char(pg_catalog.now() at time zone 'America/Sao_Paulo', 'YYYY-MM-DD HH24:MI'),
          'audiencia', 'master'
        );
        avisos := avisos || jsonb_build_array(item);
        avisos := (
          select coalesce(jsonb_agg(c.value order by c.ord), '[]'::jsonb)
            from (
              select t.value, t.ord
                from jsonb_array_elements(avisos) with ordinality as t(value, ord)
               order by t.ord desc
               limit 40
            ) c
        );
        doc := jsonb_set(doc, '{avisos}', avisos, true);
        doc := jsonb_set(doc, '{seq,aviso}', to_jsonb(idv + 1), true);
        update fln_privado.estado
           set versao = versao + 1,
               dados = doc,
               aviso_cache = avisos
         where id = p_base;
      end if;
    end if;
  end if;

  select exists (
    select 1
      from fln_privado.app_uso
     where quem = p_quem
       and sha = p_sha
  ) into ja;

  return jsonb_build_object('ok', true, 'pode', not coalesce(ja, false));
end
$function$;

create or replace function public.fln_app_baixar(
  p_segredo text,
  p_quem text,
  p_sha text,
  p_base smallint default 1
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  fez boolean := false;
begin
  perform fln_privado.conferir(p_segredo);
  if p_base not in (1, 2)
     or coalesce(p_sha, '') !~ '^[a-f0-9]{7,64}$'
     or coalesce(p_quem, '') !~ '^[am][0-9]{1,8}$' then
    return jsonb_build_object('ok', false);
  end if;

  with up as (
    insert into fln_privado.app_uso (quem, sha)
    values (p_quem, p_sha)
    on conflict (quem) do update
      set sha = excluded.sha,
          em = pg_catalog.now()
      where fln_privado.app_uso.sha is distinct from excluded.sha
    returning quem
  )
  select exists (select 1 from up) into fez;

  return jsonb_build_object('ok', coalesce(fez, false));
end
$function$;

revoke all on function public.fln_app_versao(text, text, text, boolean, smallint) from public;
revoke all on function public.fln_app_baixar(text, text, text, smallint) from public;
grant execute on function public.fln_app_versao(text, text, text, boolean, smallint) to anon, authenticated, service_role;
grant execute on function public.fln_app_baixar(text, text, text, smallint) to anon, authenticated, service_role;

create or replace function public.fln_aviso_apk(
  p_segredo text,
  p_token text,
  p_desde bigint,
  p_base smallint default 1
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  doc jsonb;
  push jsonb;
  elem jsonb;
  item jsonb;
  i int;
  achou boolean := false;
  gravar boolean := false;
  avisos jsonb;
  ultimo bigint;
  visto_novo text;
  papel text := '';
  mid int := 0;
  master_apk boolean := false;
  filtrados jsonb := '[]'::jsonb;
  destino int;
begin
  perform fln_privado.conferir(p_segredo);
  p_token := lower(regexp_replace(coalesce(p_token, ''), '[^a-f0-9]', '', 'g'));
  if length(p_token) < 32 or p_base not in (1, 2) then
    return jsonb_build_object('ok', false, 'erro', 'token');
  end if;

  select dados into doc from fln_privado.estado where id = p_base for update;
  if doc is null then
    return jsonb_build_object('ok', false, 'erro', 'aparelho');
  end if;

  avisos := public.fln_avisos(p_segredo, p_desde, p_base);
  ultimo := coalesce((avisos ->> 'ultimo')::bigint, greatest(coalesce(p_desde, 0), 0));
  visto_novo := to_char(now() at time zone 'America/Sao_Paulo', 'YYYY-MM-DD HH24:MI');
  push := coalesce(doc -> 'push', '[]'::jsonb);
  if jsonb_typeof(push) <> 'array' then
    return jsonb_build_object('ok', false, 'erro', 'aparelho');
  end if;

  for i in 0 .. jsonb_array_length(push) - 1 loop
    elem := push -> i;
    if coalesce(elem ->> 'kind', '') = 'apk'
       and lower(coalesce(elem ->> 'token', '')) = p_token then
      achou := true;
      papel := case when coalesce(elem ->> 'papel', 'admin') = 'motorista' then 'motorista' else 'admin' end;
      mid := coalesce(nullif(elem ->> 'motorista_id', '')::int, 0);
      master_apk := coalesce(elem ->> 'master', '') = '1';
      if (elem ->> 'desde') is distinct from ultimo::text
         or coalesce(elem ->> 'visto_em', '') < to_char(
           (now() at time zone 'America/Sao_Paulo') - interval '10 minutes',
           'YYYY-MM-DD HH24:MI'
         ) then
        elem := elem || jsonb_build_object('desde', ultimo, 'visto_em', visto_novo);
        push := jsonb_set(push, array[i::text], elem, false);
        gravar := true;
      end if;
    end if;
  end loop;

  if not achou then
    return jsonb_build_object('ok', false, 'erro', 'aparelho');
  end if;
  if gravar then
    update fln_privado.estado
       set dados = jsonb_set(dados, array['push'], push, true)
     where id = p_base;
  end if;

  for item in select value from jsonb_array_elements(coalesce(avisos -> 'itens', '[]'::jsonb)) loop
    if papel = 'motorista' or mid > 0 then
      if coalesce(item ->> 'audiencia', '') = 'motorista' and mid > 0 then
        for destino in
          select case
            when jsonb_typeof(m) = 'number' then (m #>> '{}')::int
            when (m #>> '{}') ~ '^[0-9]+$' then (m #>> '{}')::int
            else 0
          end
          from jsonb_array_elements(coalesce(item -> 'motoristas', '[]'::jsonb)) m
        loop
          if destino = mid then
            filtrados := filtrados || jsonb_build_array(item);
            exit;
          end if;
        end loop;
      end if;
    elsif coalesce(item ->> 'audiencia', 'admin') = 'master' then
      if master_apk then
        filtrados := filtrados || jsonb_build_array(item);
      end if;
    elsif coalesce(item ->> 'audiencia', 'admin') <> 'motorista' then
      filtrados := filtrados || jsonb_build_array(item);
    end if;
  end loop;

  return jsonb_build_object(
    'ok', true,
    'papel', papel,
    'motorista_id', mid,
    'itens', filtrados,
    'ultimo', ultimo
  );
end
$function$;
