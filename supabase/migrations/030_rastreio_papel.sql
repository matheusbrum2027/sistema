-- A variável papel tinha o mesmo nome da coluna e o Postgres recusava o insert.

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
  v_papel text := lower(trim(coalesce(p_papel, '')));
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
  if v_papel not in ('cliente', 'motorista') then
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
      and r.papel = v_papel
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
    v_papel,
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

notify pgrst, 'reload schema';
