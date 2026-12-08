-- O ping passa a devolver o identificador do aparelho só para o servidor reenviar ao Traccar.
-- A resposta pública continua sem esse campo: o PHP remove antes de entregar ao navegador.

create or replace function public.fln_rastreio_ping(
  p_segredo text,
  p_token text,
  p_lat double precision,
  p_lng double precision,
  p_precisao double precision
)
returns jsonb
language plpgsql
volatile
security definer
set search_path to ''
as $function$
declare
  linha fln_privado.rastreio%rowtype;
  metros numeric := 0;
  qtd int;
begin
  if p_token !~ '^[a-f0-9]{48}$' then
    return jsonb_build_object('ok', false);
  end if;
  if p_lat is null or p_lng is null
     or p_lat < -90 or p_lat > 90
     or p_lng < -180 or p_lng > 180
     or (p_lat = 0 and p_lng = 0) then
    return jsonb_build_object('ok', false, 'erro', 'ponto');
  end if;
  select * into linha from fln_privado.rastreio where token = p_token for update;
  if not found then
    return jsonb_build_object('ok', false);
  end if;
  if linha.status not in ('aguardando', 'ao_vivo') then
    return jsonb_build_object('ok', false, 'erro', 'encerrado', 'status', linha.status);
  end if;
  if linha.ultimo_em is not null and linha.ultimo_em > pg_catalog.now() - interval '8 seconds' then
    return jsonb_build_object(
      'ok', true,
      'pulado', true,
      'status', linha.status,
      'km', linha.km,
      'traccar_uid', linha.traccar_uid
    );
  end if;
  select count(*) into qtd from fln_privado.rastreio_ponto where rastreio_id = linha.id;
  if qtd >= 1500 then
    return jsonb_build_object('ok', false, 'erro', 'limite', 'status', linha.status);
  end if;
  if linha.ultimo_lat is not null and linha.ultimo_lng is not null then
    metros := fln_privado.rastreio_metros(linha.ultimo_lat, linha.ultimo_lng, p_lat, p_lng);
    if metros < 12 or metros > 5000 or coalesce(p_precisao, 0) > 150 then
      metros := 0;
    end if;
  end if;
  insert into fln_privado.rastreio_ponto (rastreio_id, lat, lng, precisao)
  values (linha.id, p_lat, p_lng, p_precisao);
  update fln_privado.rastreio
     set status = 'ao_vivo',
         iniciado_em = coalesce(iniciado_em, pg_catalog.now()),
         ultimo_lat = p_lat,
         ultimo_lng = p_lng,
         ultimo_em = pg_catalog.now(),
         km = km + round((metros / 1000)::numeric, 2)
   where id = linha.id;
  return jsonb_build_object('ok', true, 'status', 'ao_vivo', 'traccar_uid', linha.traccar_uid);
end
$function$;

create or replace function public.fln_rastreio_traccar_pendente(p_segredo text)
returns jsonb
language plpgsql
stable
security definer
set search_path to ''
as $function$
begin
  perform fln_privado.conferir(p_segredo);
  return coalesce((
    select jsonb_agg(jsonb_build_object(
      'device_id', traccar_device_id,
      'uid', traccar_uid,
      'lat', ultimo_lat,
      'lng', ultimo_lng
    ))
    from fln_privado.rastreio
    where status = 'ao_vivo'
      and traccar_uid ~ '^trk[a-f0-9]{32}$'
      and coalesce(traccar_device_id, 0) > 0
      and ultimo_lat is not null
      and ultimo_lng is not null
      and ultimo_em > pg_catalog.now() - interval '12 hours'
  ), '[]'::jsonb);
end
$function$;

revoke all on function public.fln_rastreio_ping(text, text, double precision, double precision, double precision) from public;
revoke all on function public.fln_rastreio_traccar_pendente(text) from public;
grant execute on function public.fln_rastreio_ping(text, text, double precision, double precision, double precision) to anon, authenticated, service_role;
grant execute on function public.fln_rastreio_traccar_pendente(text) to anon, authenticated, service_role;

notify pgrst, 'reload schema';
