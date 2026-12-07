-- Traccar no link de rastreio. As colunas novas não entram nas respostas do celular.
-- fln_rastreio_publico, fln_rastreio_ping e fln_rastreio_fim continuam com o jsonb de antes.

alter table fln_privado.rastreio
  add column if not exists traccar_device_id integer,
  add column if not exists traccar_uid text,
  add column if not exists traccar_share_token text,
  add column if not exists traccar_share_expira timestamptz;

create unique index if not exists rastreio_traccar_uid
  on fln_privado.rastreio (traccar_uid)
  where traccar_uid is not null;

revoke all on table fln_privado.rastreio from public, anon, authenticated;

create or replace function public.fln_rastreio_criar(
  p_segredo text,
  p_base smallint,
  p_reserva integer,
  p_papel text,
  p_nome text,
  p_telefone text,
  p_obs text,
  p_empresa text
)
returns jsonb
language plpgsql
volatile
security definer
set search_path to ''
as $function$
declare
  agora timestamp := (pg_catalog.now() at time zone 'America/Sao_Paulo');
  elem jsonb;
  papel text := lower(trim(coalesce(p_papel, '')));
  ida timestamp;
  volta timestamp;
  futuro boolean;
  novo_id bigint;
  novo_token text;
  origem text;
  destino text;
  quando text;
begin
  perform fln_privado.conferir(p_segredo);
  if papel not in ('cliente', 'motorista') then
    raise exception 'papel_invalido' using errcode = 'P0001';
  end if;
  if coalesce(p_reserva, 0) <= 0 then
    raise exception 'reserva_obrigatoria' using errcode = 'P0001';
  end if;
  select t.elem
    into elem
  from fln_privado.estado e
  cross join lateral jsonb_array_elements(coalesce(e.transfers_doc, '[]'::jsonb)) t(elem)
  where e.id = p_base
    and (t.elem->>'id')::int = p_reserva
  limit 1;
  if elem is null then
    raise exception 'reserva_ausente' using errcode = 'P0001';
  end if;
  if lower(coalesce(elem->>'status', '')) in ('cancelada', 'concluida', 'concluída') then
    raise exception 'reserva_passada' using errcode = 'P0001';
  end if;
  ida := fln_privado.rastreio_instante(elem->>'data', elem->>'hora');
  if coalesce(elem->>'tipo', '') = 'ida_volta' then
    volta := fln_privado.rastreio_instante(elem->>'data_volta', elem->>'hora_volta');
  end if;
  futuro := (ida is not null and ida > agora) or (volta is not null and volta > agora);
  if not futuro then
    raise exception 'reserva_passada' using errcode = 'P0001';
  end if;
  if exists (
    select 1 from fln_privado.rastreio r
    where r.reserva_id = p_reserva
      and r.papel = papel
      and r.status in ('aguardando', 'ao_vivo')
  ) then
    raise exception 'link_aberto' using errcode = 'P0001';
  end if;
  novo_token := encode(extensions.gen_random_bytes(24), 'hex');
  origem := left(coalesce(elem->>'origem', ''), 160);
  destino := left(coalesce(elem->>'destino', ''), 160);
  quando := to_char(
    case
      when ida is not null and ida > agora then ida
      else volta
    end,
    'DD/MM/YYYY HH24:MI'
  );
  insert into fln_privado.rastreio (
    token, reserva_id, papel, nome, telefone, obs, origem, destino, quando, empresa
  ) values (
    novo_token,
    p_reserva,
    papel,
    left(trim(coalesce(p_nome, '')), 80),
    left(trim(coalesce(p_telefone, '')), 30),
    left(trim(coalesce(p_obs, '')), 400),
    origem,
    destino,
    coalesce(quando, ''),
    left(trim(coalesce(p_empresa, '')), 80)
  )
  returning id into novo_id;
  return jsonb_build_object('ok', true, 'id', novo_id, 'token', novo_token, 'quando', coalesce(quando, ''));
end
$function$;

create or replace function public.fln_rastreio_painel(p_segredo text, p_base smallint)
returns jsonb
language plpgsql
stable
security definer
set search_path to ''
as $function$
declare
  agora timestamp := (pg_catalog.now() at time zone 'America/Sao_Paulo');
  futuras jsonb;
  ativos jsonb;
  historico jsonb;
begin
  perform fln_privado.conferir(p_segredo);
  with viagens as (
    select
      (elem->>'id')::int as id,
      left(coalesce(elem->>'cliente', ''), 80) as cliente,
      left(coalesce(elem->>'telefone', ''), 30) as telefone,
      left(coalesce(elem->>'origem', ''), 160) as origem,
      left(coalesce(elem->>'destino', ''), 160) as destino,
      left(coalesce(elem->>'tipo', ''), 20) as tipo,
      coalesce((elem->>'motorista_id')::int, 0) as motorista_id,
      coalesce((elem->>'motorista_volta_id')::int, 0) as motorista_volta_id,
      fln_privado.rastreio_instante(elem->>'data', elem->>'hora') as ida,
      case
        when coalesce(elem->>'tipo', '') = 'ida_volta'
          then fln_privado.rastreio_instante(elem->>'data_volta', elem->>'hora_volta')
        else null
      end as volta
    from fln_privado.estado e
    cross join lateral jsonb_array_elements(coalesce(e.transfers_doc, '[]'::jsonb)) elem
    where e.id = p_base
      and lower(coalesce(elem->>'status', '')) not in ('cancelada', 'concluida', 'concluída')
  ),
  futuras_src as (
    select *
    from viagens
    where (ida is not null and ida > agora)
       or (volta is not null and volta > agora)
    order by least(
      case when ida is not null and ida > agora then ida else '9999-12-31'::timestamp end,
      case when volta is not null and volta > agora then volta else '9999-12-31'::timestamp end
    ), id
    limit 2000
  )
  select coalesce(jsonb_agg(s.obj order by s.ord, s.id), '[]'::jsonb)
    into futuras
  from (
    select
      id,
      least(
        case when ida is not null and ida > agora then ida else '9999-12-31'::timestamp end,
        case when volta is not null and volta > agora then volta else '9999-12-31'::timestamp end
      ) as ord,
      jsonb_build_object(
        'id', id,
        'cliente', cliente,
        'telefone', telefone,
        'origem', origem,
        'destino', destino,
        'tipo', tipo,
        'motorista_id', motorista_id,
        'motorista_volta_id', motorista_volta_id,
        'ida', to_char(ida, 'YYYY-MM-DD HH24:MI'),
        'volta', to_char(volta, 'YYYY-MM-DD HH24:MI')
      ) as obj
    from futuras_src
  ) s;

  select coalesce(jsonb_agg(jsonb_build_object(
    'id', r.id,
    'token', r.token,
    'reserva_id', r.reserva_id,
    'papel', r.papel,
    'nome', r.nome,
    'telefone', r.telefone,
    'obs', r.obs,
    'status', r.status,
    'origem', r.origem,
    'destino', r.destino,
    'quando', r.quando,
    'criado_em', r.criado_em,
    'iniciado_em', r.iniciado_em,
    'encerrado_em', r.encerrado_em,
    'comunicado_em', r.comunicado_em,
    'km', r.km,
    'ultimo_em', r.ultimo_em,
    'traccar', nullif(r.traccar_share_token, '')
  ) order by r.criado_em desc), '[]'::jsonb)
    into ativos
  from fln_privado.rastreio r
  where r.status in ('aguardando', 'ao_vivo');

  select coalesce(jsonb_agg(x.obj), '[]'::jsonb)
    into historico
  from (
    select jsonb_build_object(
      'id', r.id,
      'reserva_id', r.reserva_id,
      'papel', r.papel,
      'nome', r.nome,
      'telefone', r.telefone,
      'obs', r.obs,
      'status', r.status,
      'origem', r.origem,
      'destino', r.destino,
      'quando', r.quando,
      'criado_em', r.criado_em,
      'iniciado_em', r.iniciado_em,
      'encerrado_em', r.encerrado_em,
      'km', r.km
    ) as obj
    from fln_privado.rastreio r
    where r.status in ('concluido', 'encerrado')
    order by coalesce(r.encerrado_em, r.criado_em) desc
    limit 40
  ) x;

  return jsonb_build_object('futuras', futuras, 'ativos', ativos, 'historico', historico);
end
$function$;

create or replace function public.fln_rastreio_traccar(
  p_segredo text,
  p_id bigint,
  p_device_id integer,
  p_uid text,
  p_share text,
  p_expira timestamptz
)
returns jsonb
language plpgsql
volatile
security definer
set search_path to ''
as $function$
declare
  share_ok text := nullif(trim(coalesce(p_share, '')), '');
  n int;
begin
  perform fln_privado.conferir(p_segredo);
  if coalesce(p_id, 0) <= 0
     or coalesce(p_device_id, 0) <= 0
     or coalesce(p_uid, '') !~ '^trk[a-f0-9]{32}$' then
    return jsonb_build_object('ok', false);
  end if;
  if share_ok is not null and (char_length(share_ok) > 512 or share_ok ~ '\s') then
    share_ok := null;
  end if;
  update fln_privado.rastreio
     set traccar_device_id = p_device_id,
         traccar_uid = p_uid,
         traccar_share_token = share_ok,
         traccar_share_expira = case when share_ok is null then null else p_expira end
   where id = p_id
     and status in ('aguardando', 'ao_vivo');
  get diagnostics n = row_count;
  return jsonb_build_object('ok', n = 1);
end
$function$;

revoke all on function public.fln_rastreio_traccar(text, bigint, integer, text, text, timestamptz) from public;
grant execute on function public.fln_rastreio_traccar(text, bigint, integer, text, text, timestamptz) to anon, authenticated, service_role;

notify pgrst, 'reload schema';
