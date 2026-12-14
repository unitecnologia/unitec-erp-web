<?php

namespace App\Support\TikTokShop;

use App\Models\ForcaVendasOrder;
use App\Models\Pedido;
use App\Models\Person;
use App\Support\Erp\CepLookupService;
use App\Support\Erp\DocumentoBrasileiroValidator;
use App\Support\Erp\Nfe\NfeClienteCadastro;
use App\Support\Erp\PersonCpfCnpjUnicidade;
use App\Support\Erp\PersonDocumentoDuplicadoException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * TikTok Shop: identifica ou cadastra o COMPRADOR (cliente da venda e da NF-e), sem inventar dados.
 *
 * - Chave: CPF (ou CNPJ) válido. O nome fiscal é o `cpf_name` da API (o nome do destinatário não serve: vem curto
 *   ou mascarado). Sem documento válido ou sem nome fiscal, o pedido fica no Consumidor Final.
 * - Endereço: só pelo CEP, com o CepLookupService do ERP (logradouro, bairro, cidade, UF e IBGE). Só preenche campo
 *   vazio e só quando o cadastro não tem outro CEP; nunca sobrescreve dado já cadastrado. O número vem do pedido
 *   apenas quando é inequívoco (dígitos ou "s/n").
 * - NF-e: quando a TikTok exige nota (need_upload_invoice), confere o cadastro com a mesma regra do ERP
 *   (NfeClienteCadastro) e devolve o que falta, para sinalizar no Monitor e bloquear o faturamento.
 */
class TiktokCompradorService
{
    /** need_upload_invoice que indica nota fiscal exigida (UNKNOWN e NO_NEED não exigem). */
    private const NOTA_EXIGIDA = ['NEED_INVOICE', 'INVOICE_PROCESSING', 'INVOICE_UPLOADED'];

    public static function notaExigida(?string $situacaoNota): bool
    {
        return in_array(strtoupper(trim((string) $situacaoNota)), self::NOTA_EXIGIDA, true);
    }

    /**
     * Número do endereço só quando uma das linhas é, inteira, um número ou "s/n" (nunca interpreta texto livre).
     *
     * @param  array<string, mixed>  $endereco  recipient_address da API
     */
    public static function numeroDoEndereco(array $endereco): ?string
    {
        foreach (['address_line1', 'address_line2', 'address_line3', 'address_line4'] as $chave) {
            $linha = trim((string) ($endereco[$chave] ?? ''));

            if ($linha === '' || str_contains($linha, '*')) {
                continue;
            }

            if (preg_match('/^(?:n[º°o]?\.?\s*)?(s\s*\/?\s*n(?:[º°])?|\d{1,6}[A-Za-z]?)$/iu', $linha, $m) === 1) {
                $valor = mb_strtoupper(preg_replace('/\s+/', '', $m[1]) ?? '', 'UTF-8');

                return str_starts_with($valor, 'S') ? 'S/N' : $valor;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $comprador  {cpf, nome_fiscal, cep, uf, numero}
     * @return array{person: Person, faltando: list<string>, cep_falhou: bool}
     */
    public function resolver(array $comprador, bool $nfeExigida): array
    {
        $doc = preg_replace('/\D/', '', (string) ($comprador['cpf'] ?? '')) ?? '';
        $valido = (strlen($doc) === 11 && DocumentoBrasileiroValidator::isValidCpf($doc))
            || (strlen($doc) === 14 && DocumentoBrasileiroValidator::isValidCnpj($doc));

        if (! $valido) {
            return $this->consumidorFinal($nfeExigida, 'CPF válido do comprador');
        }

        $nomeFiscal = trim((string) ($comprador['nome_fiscal'] ?? ''));
        $pessoa = app(PersonCpfCnpjUnicidade::class)->encontrar($doc);

        if (! $pessoa) {
            if ($nomeFiscal === '' || str_contains($nomeFiscal, '*')) {
                return $this->consumidorFinal($nfeExigida, 'nome fiscal do comprador (cpf_name)');
            }

            $pessoa = $this->cadastrar($doc, $nomeFiscal);
        } elseif (! $pessoa->is_cliente) {
            $pessoa->forceFill(['is_cliente' => true])->save();
        }

        $cepFalhou = $this->completarEndereco($pessoa, $comprador);

        return [
            'person' => $pessoa->fresh() ?? $pessoa,
            'faltando' => $nfeExigida ? NfeClienteCadastro::camposFaltantesDoCliente($pessoa->fresh() ?? $pessoa) : [],
            'cep_falhou' => $cepFalhou,
        ];
    }

    /**
     * Estado do comprador gravado no pedido (payload.comprador_nfe): leitura barata para o Monitor e o faturamento.
     *
     * @return array{exigida: bool, pendente: bool, faltando: list<string>, person_id: int|null}
     */
    public static function estado(?Person $cliente, bool $nfeExigida): array
    {
        $faltando = $nfeExigida ? NfeClienteCadastro::camposFaltantesDoCliente($cliente) : [];

        return [
            'exigida' => $nfeExigida,
            'pendente' => $nfeExigida && $faltando !== [],
            'faltando' => array_values($faltando),
            'person_id' => $cliente?->getKey() !== null ? (int) $cliente->getKey() : null,
        ];
    }

    /**
     * Reavalia, só no banco (sem rede), o cliente atual do DAV de um pedido TikTok em aberto — por exemplo depois
     * de o usuário completar o cadastro. Atualiza payload.comprador_nfe.
     *
     * @return bool true quando o estado gravado mudou
     */
    public function reavaliar(ForcaVendasOrder $order): bool
    {
        $payload = is_array($order->payload) ? $order->payload : [];
        $atual = is_array($payload['comprador_nfe'] ?? null) ? $payload['comprador_nfe'] : null;

        if ($atual === null || ! $order->pedido_id) {
            return false;
        }

        $pedido = Pedido::query()->find((int) $order->pedido_id);
        $cliente = $pedido ? Person::query()->find((int) $pedido->cliente_id) : null;
        $novo = self::estado($cliente, (bool) ($atual['exigida'] ?? false));

        if ($novo === $atual) {
            return false;
        }

        $payload['comprador_nfe'] = $novo;
        $order->forceFill(['payload' => $payload])->save();

        return true;
    }

    /**
     * @return array{person: Person, faltando: list<string>, cep_falhou: bool}
     */
    private function consumidorFinal(bool $nfeExigida, string $motivo): array
    {
        return [
            'person' => Person::resolveConsumidorFinal(),
            'faltando' => $nfeExigida ? [$motivo] : [],
            'cep_falhou' => false,
        ];
    }

    private function cadastrar(string $doc, string $nomeFiscal): Person
    {
        try {
            app(PersonCpfCnpjUnicidade::class)->assertDisponivel($doc);
        } catch (PersonDocumentoDuplicadoException $e) {
            if ($e->existente) {
                return $e->existente;
            }

            throw $e;
        }

        return Person::query()->create([
            'codigo' => Person::nextCodigo(),
            'pessoa_tipo' => strlen($doc) > 11 ? Person::PESSOA_JURIDICA : Person::PESSOA_FISICA,
            'nome_razao' => mb_strtoupper(Str::limit($nomeFiscal, 120, ''), 'UTF-8'),
            'cpf_cnpj' => $doc,
            'is_cliente' => true,
            'ativo' => true,
        ]);
    }

    /**
     * Completa só o que está vazio. Devolve true quando a consulta de CEP falhou (vale tentar de novo depois).
     *
     * @param  array<string, mixed>  $comprador
     */
    private function completarEndereco(Person $pessoa, array $comprador): bool
    {
        $cep = preg_replace('/\D/', '', (string) ($comprador['cep'] ?? '')) ?? '';
        $numero = trim((string) ($comprador['numero'] ?? ''));
        $campos = [];

        if ($numero !== '' && trim((string) $pessoa->numero) === '') {
            $campos['numero'] = $numero;
        }

        $cepFalhou = false;
        $cepCadastro = preg_replace('/\D/', '', (string) $pessoa->cep) ?? '';

        // Cadastro com outro CEP é endereço próprio do cliente: não mistura com o do pedido.
        if (strlen($cep) === 8 && ($cepCadastro === '' || $cepCadastro === $cep)) {
            $faltaAlgo = trim((string) $pessoa->endereco) === '' || trim((string) $pessoa->bairro) === ''
                || trim((string) $pessoa->cidade_nome) === '' || trim((string) $pessoa->uf) === ''
                || ! CepLookupService::isValidIbgeCode($pessoa->cidade_codigo !== null ? (string) $pessoa->cidade_codigo : null)
                || strlen($cepCadastro) !== 8;

            if ($faltaAlgo) {
                try {
                    $achado = app(CepLookupService::class)->lookup($cep);
                    $ufPedido = strtoupper(trim((string) ($comprador['uf'] ?? '')));

                    if ($ufPedido !== '' && $ufPedido !== strtoupper((string) $achado['uf'])) {
                        // A TikTok e o CEP discordam: não preenche nada.
                        Log::info('tiktok.comprador.cep_divergente', ['pessoa_id' => $pessoa->getKey()]);
                    } else {
                        foreach (['endereco', 'bairro', 'cidade_nome', 'uf', 'cidade_codigo'] as $campo) {
                            if (trim((string) ($pessoa->{$campo} ?? '')) === '' && trim((string) ($achado[$campo] ?? '')) !== '') {
                                $campos[$campo] = $achado[$campo];
                            }
                        }

                        if ($cepCadastro === '') {
                            $campos['cep'] = $achado['cep'];
                        }
                    }
                } catch (\Throwable $e) {
                    $cepFalhou = true;
                    Log::info('tiktok.comprador.cep_falhou', ['pessoa_id' => $pessoa->getKey(), 'erro' => Str::limit($e->getMessage(), 120, '')]);
                }
            }
        }

        if ($campos !== []) {
            $pessoa->forceFill($campos)->save();
        }

        return $cepFalhou;
    }
}
