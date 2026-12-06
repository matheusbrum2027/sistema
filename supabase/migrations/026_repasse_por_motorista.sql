-- O painel do motorista precisa do mapa de repasse e dos extras.
-- Sem isso a lista só tem o total e o valor aparece inteiro para o principal.

create or replace function fln_privado.transfers_colunar(p_doc jsonb, p_de text, p_ate text)
returns jsonb
language sql
stable
set search_path to ''
as $function$
  select jsonb_build_object(
    'c', jsonb_build_array(
      'id','cliente_id','cliente','telefone','email','tipo','categoria','origem','destino','data','hora',
      'data_volta','hora_volta','valor','repasse','status','canal','pax','motorista_id','veiculo_id','pago',
      'pago_em','meio','faturado','fatura','faturado_em','contrato','contrato_em','no_funil','criado_em',
      'linha','documento','cupom','quem','motorista_volta_id','esconder_valores','qtd_horas','conjunto',
      'repasses','extras','ordem'
    ),
    'r', coalesce((
      select jsonb_agg(jsonb_build_array(
        t.elem->'id', t.elem->'cliente_id', t.elem->'cliente', t.elem->'telefone', t.elem->'email',
        t.elem->'tipo', t.elem->'categoria', t.elem->'origem', t.elem->'destino', t.elem->'data', t.elem->'hora',
        t.elem->'data_volta', t.elem->'hora_volta', t.elem->'valor', t.elem->'repasse', t.elem->'status',
        t.elem->'canal', t.elem->'pax', t.elem->'motorista_id', t.elem->'veiculo_id', t.elem->'pago',
        t.elem->'pago_em', t.elem->'meio', t.elem->'faturado', t.elem->'fatura', t.elem->'faturado_em',
        t.elem->'contrato', t.elem->'contrato_em', t.elem->'no_funil', t.elem->'criado_em', t.elem->'linha',
        t.elem->'documento', t.elem->'cupom', t.elem->'quem', t.elem->'motorista_volta_id',
        t.elem->'esconder_valores', t.elem->'qtd_horas', t.elem->'conjunto',
        t.elem->'repasses', t.elem->'extras', t.elem->'ordem'
      ) order by (t.elem->>'id')::int)
      from jsonb_array_elements(coalesce(p_doc, '[]'::jsonb)) as t(elem)
      where coalesce(p_de, '') = '' or coalesce(p_ate, '') = ''
         or coalesce(t.elem->>'data', '') between p_de and p_ate
         or coalesce(t.elem->>'data_volta', '') between p_de and p_ate
    ), '[]'::jsonb)
  );
$function$;
