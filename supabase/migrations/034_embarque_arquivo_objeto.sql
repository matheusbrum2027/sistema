-- A leitura da foto devolve o caminho no R2. O arquivo em si não volta pelo banco.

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

  select f.reserva_id, f.motorista_id, f.angulo, f.objeto, f.bytes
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
    'objeto', coalesce(foto.objeto, ''),
    'foto', case when foto.bytes is null then '' else encode(foto.bytes, 'base64') end
  );
end
$function$;
