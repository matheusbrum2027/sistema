-- A foto em si fica no R2. Aqui só o caminho, dentro da pasta do motorista.

alter table fln_privado.embarque_foto add column if not exists objeto text;
alter table fln_privado.embarque_foto alter column bytes drop not null;

drop function if exists public.fln_embarque_gravar(text, smallint, bigint, bigint, text, text);

create or replace function public.fln_embarque_gravar(
  p_segredo text,
  p_base smallint,
  p_reserva bigint,
  p_motorista bigint,
  p_angulo text,
  p_objeto text
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  novo bigint;
  esperado text;
begin
  perform fln_privado.conferir(p_segredo);
  esperado := '^motoristas/' || p_motorista::text || '-[a-z0-9-]{1,40}/reservas/'
    || p_reserva::text || '/' || p_angulo || '-[a-f0-9]{8}\.jpg$';
  if p_base not in (1, 2)
     or p_reserva is null or p_reserva <= 0
     or p_motorista is null or p_motorista <= 0
     or p_angulo not in ('frente', 'lateral', 'porta', 'painel', 'bagagem', 'referencia')
     or p_objeto is null
     or p_objeto !~ esperado then
    return jsonb_build_object('ok', false, 'erro', 'caminho');
  end if;

  insert into fln_privado.embarque_foto (base, reserva_id, motorista_id, angulo, objeto, bytes)
  values (p_base, p_reserva, p_motorista, p_angulo, p_objeto, null)
  on conflict (base, reserva_id, motorista_id, angulo)
  do update set objeto = excluded.objeto, bytes = null, criado_em = pg_catalog.now()
  returning id into novo;

  return jsonb_build_object('ok', true, 'id', novo, 'objeto', p_objeto);
end
$function$;

create or replace function public.fln_embarque_lista(
  p_segredo text,
  p_base smallint,
  p_reserva bigint,
  p_motorista bigint
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  itens jsonb;
begin
  perform fln_privado.conferir(p_segredo);
  if p_base not in (1, 2) or p_reserva is null or p_reserva <= 0 or p_motorista is null or p_motorista < 0 then
    return jsonb_build_object('ok', false, 'itens', '[]'::jsonb);
  end if;

  select coalesce(jsonb_agg(jsonb_build_object(
    'id', f.id,
    'reserva_id', f.reserva_id,
    'motorista_id', f.motorista_id,
    'angulo', f.angulo,
    'objeto', coalesce(f.objeto, '')
  ) order by f.motorista_id, f.angulo), '[]'::jsonb)
    into itens
  from fln_privado.embarque_foto f
  where f.base = p_base
    and f.reserva_id = p_reserva
    and (p_motorista = 0 or f.motorista_id = p_motorista);

  return jsonb_build_object('ok', true, 'itens', itens);
end
$function$;

revoke all on function public.fln_embarque_gravar(text, smallint, bigint, bigint, text, text) from public;
grant execute on function public.fln_embarque_gravar(text, smallint, bigint, bigint, text, text) to anon, authenticated, service_role;
