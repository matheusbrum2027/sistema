-- Fotos do embarque ficam fora do JSON da reserva.
-- Cada linha pertence a uma reserva e a um motorista. Outro motorista não lê.

create table if not exists fln_privado.embarque_foto (
  id bigint generated always as identity primary key,
  base smallint not null,
  reserva_id bigint not null,
  motorista_id bigint not null,
  angulo text not null,
  bytes bytea not null,
  criado_em timestamptz not null default pg_catalog.now(),
  constraint embarque_foto_base check (base in (1, 2)),
  constraint embarque_foto_reserva check (reserva_id > 0),
  constraint embarque_foto_motorista check (motorista_id > 0),
  constraint embarque_foto_angulo check (
    angulo in ('frente', 'lateral', 'porta', 'painel', 'bagagem', 'referencia')
  ),
  constraint embarque_foto_unica unique (base, reserva_id, motorista_id, angulo)
);

revoke all on table fln_privado.embarque_foto from public, anon, authenticated;

create index if not exists embarque_foto_reserva_idx
  on fln_privado.embarque_foto (base, reserva_id, motorista_id);

create or replace function public.fln_embarque_gravar(
  p_segredo text,
  p_base smallint,
  p_reserva bigint,
  p_motorista bigint,
  p_angulo text,
  p_foto text
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  bin bytea;
  novo bigint;
begin
  perform fln_privado.conferir(p_segredo);
  if p_base not in (1, 2)
     or p_reserva is null or p_reserva <= 0
     or p_motorista is null or p_motorista <= 0
     or p_angulo not in ('frente', 'lateral', 'porta', 'painel', 'bagagem', 'referencia')
     or p_foto is null
     or length(p_foto) < 1000
     or length(p_foto) > 900000 then
    return jsonb_build_object('ok', false, 'erro', 'dados');
  end if;

  begin
    bin := decode(p_foto, 'base64');
  exception
    when others then
      return jsonb_build_object('ok', false, 'erro', 'arquivo');
  end;

  if octet_length(bin) < 8000 or octet_length(bin) > 700000 then
    return jsonb_build_object('ok', false, 'erro', 'tamanho');
  end if;

  insert into fln_privado.embarque_foto (base, reserva_id, motorista_id, angulo, bytes)
  values (p_base, p_reserva, p_motorista, p_angulo, bin)
  on conflict (base, reserva_id, motorista_id, angulo)
  do update set bytes = excluded.bytes, criado_em = pg_catalog.now()
  returning id into novo;

  return jsonb_build_object('ok', true, 'id', novo);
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
    'angulo', f.angulo
  ) order by f.motorista_id, f.angulo), '[]'::jsonb)
    into itens
  from fln_privado.embarque_foto f
  where f.base = p_base
    and f.reserva_id = p_reserva
    and (p_motorista = 0 or f.motorista_id = p_motorista);

  return jsonb_build_object('ok', true, 'itens', itens);
end
$function$;

create or replace function public.fln_embarque_arquivo(
  p_segredo text,
  p_base smallint,
  p_id bigint,
  p_motorista bigint
)
returns jsonb
language plpgsql
security definer
set search_path to ''
as $function$
declare
  foto record;
begin
  perform fln_privado.conferir(p_segredo);
  if p_base not in (1, 2) or p_id is null or p_id <= 0 or p_motorista is null or p_motorista < 0 then
    return jsonb_build_object('ok', false);
  end if;

  select f.reserva_id, f.motorista_id, f.angulo, f.bytes
    into foto
  from fln_privado.embarque_foto f
  where f.id = p_id
    and f.base = p_base
    and (p_motorista = 0 or f.motorista_id = p_motorista);

  if foto is null then
    return jsonb_build_object('ok', false);
  end if;

  return jsonb_build_object(
    'ok', true,
    'reserva_id', foto.reserva_id,
    'motorista_id', foto.motorista_id,
    'angulo', foto.angulo,
    'foto', encode(foto.bytes, 'base64')
  );
end
$function$;

revoke all on function public.fln_embarque_gravar(text, smallint, bigint, bigint, text, text) from public;
revoke all on function public.fln_embarque_lista(text, smallint, bigint, bigint) from public;
revoke all on function public.fln_embarque_arquivo(text, smallint, bigint, bigint) from public;

grant execute on function public.fln_embarque_gravar(text, smallint, bigint, bigint, text, text) to anon, authenticated, service_role;
grant execute on function public.fln_embarque_lista(text, smallint, bigint, bigint) to anon, authenticated, service_role;
grant execute on function public.fln_embarque_arquivo(text, smallint, bigint, bigint) to anon, authenticated, service_role;
