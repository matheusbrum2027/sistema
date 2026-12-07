-- O token de compartilhamento do Traccar 6.17 tem mais de 180 caracteres.
-- A função continua devolvendo só ok e continua exigindo o segredo.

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

notify pgrst, 'reload schema';
