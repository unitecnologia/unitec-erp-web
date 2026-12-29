@php
    /** @var \App\Models\ForcaVendasOrder $record */
    $record = $getRecord();
    $modo = \App\Support\ForcaVendas\MonitorVendasGridColunasPreferences::normalizeClienteModo(
        $this->monitorClienteModo ?? null
    );
    $valores = \App\Support\ForcaVendas\MonitorVendasGridColunasPreferences::clienteValores($record);
    $texto = $valores[$modo] ?? $valores['nome'];
@endphp
<span
    class="erp-fv-mon-cliente"
    data-erp-fv-mon-cli
    data-nome="{{ $valores['nome'] }}"
    data-fantasia="{{ $valores['fantasia'] }}"
    data-codigo="{{ $valores['codigo'] }}"
    data-cpf_cnpj="{{ $valores['cpf_cnpj'] }}"
    data-cidade="{{ $valores['cidade'] }}"
    data-bairro="{{ $valores['bairro'] }}"
    data-endereco="{{ $valores['endereco'] }}"
    title="{{ $texto }}"
>{{ $texto }}</span>
