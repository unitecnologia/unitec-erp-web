<?php

namespace App\Support\Erp;

use App\Models\Person;

/**
 * Enter com CPF/CNPJ no fechamento (PDV / OS / FV): localiza cliente ativo ou diz se cabe cadastro.
 */
final class ClienteFechamentoDocumento
{
    /**
     * @return array{
     *   status: 'incompleto'|'encontrado'|'ja_cadastrado'|'invalido'|'nao_encontrado',
     *   digits: string,
     *   cliente: ?Person,
     *   mensagem: ?string
     * }
     */
    public function analisar(string $termo): array
    {
        $digits = DocumentoBrasileiroValidator::digits($termo);

        if (! in_array(strlen($digits), [11, 14], true)) {
            return $this->resultado('incompleto', $digits);
        }

        $cliente = Person::query()
            ->where('cpf_cnpj_digits', $digits)
            ->where('is_cliente', true)
            ->where('ativo', true)
            ->first();

        if ($cliente) {
            return $this->resultado('encontrado', $digits, $cliente);
        }

        if (app(PersonCpfCnpjUnicidade::class)->encontrar($digits)) {
            return $this->resultado(
                'ja_cadastrado',
                $digits,
                null,
                'Este CPF/CNPJ já existe, mas não está disponível como cliente ativo.',
            );
        }

        $invalido = DocumentoBrasileiroValidator::mensagemCpfCnpj($digits);

        if ($invalido !== null) {
            return $this->resultado('invalido', $digits, null, $invalido);
        }

        return $this->resultado('nao_encontrado', $digits);
    }

    /**
     * @return array{
     *   status: 'incompleto'|'encontrado'|'ja_cadastrado'|'invalido'|'nao_encontrado',
     *   digits: string,
     *   cliente: ?Person,
     *   mensagem: ?string
     * }
     */
    private function resultado(string $status, string $digits, ?Person $cliente = null, ?string $mensagem = null): array
    {
        return [
            'status' => $status,
            'digits' => $digits,
            'cliente' => $cliente,
            'mensagem' => $mensagem,
        ];
    }
}
