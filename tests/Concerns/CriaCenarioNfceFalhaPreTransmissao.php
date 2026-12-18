<?php

namespace Tests\Concerns;

use App\Models\Empresa;
use App\Models\PdvCaixaSessao;
use App\Models\PdvVenda;
use App\Models\PdvVendaItem;
use App\Models\PdvVendaPagamento;
use App\Models\Product;
use App\Models\Terminal;
use App\Models\User;
use App\Models\VendasParametro;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\TerminalResolver;
use App\Support\Fiscal\NfceTerminalSequencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

trait CriaCenarioNfceFalhaPreTransmissao
{
    /** @var list<int> */
    private array $empresasCenarioNfce = [];

    /** @var list<int> */
    private array $produtosCenarioNfce = [];

    /** @var list<string> */
    private array $certificadosCenarioNfce = [];

    /**
     * @return array{empresa: Empresa, parametros: VendasParametro, terminal: Terminal, venda: PdvVenda, product: Product}
     */
    protected function montarCenarioNfceFalhaPreTransmissao(bool $certificadoValido, bool $cstVazio): array
    {
        $sufixo = (string) random_int(100000, 999999);
        $cnpj = '88'.str_pad($sufixo, 12, '0', STR_PAD_LEFT);

        $empresa = Empresa::query()->create([
            'codigo' => random_int(8000, 8999),
            'nome' => 'EMPRESA NFCE FALHA '.$sufixo,
            'razao_social' => 'EMPRESA NFCE FALHA '.$sufixo,
            'fantasia' => 'NFCE FALHA',
            'cnpj' => $cnpj,
            'ie' => '255000000',
            'regime_tributario' => 'simples',
            'uf' => 'SC',
            'cidade' => 'Florianopolis',
            'cidade_codigo' => '4205407',
            'endereco' => 'RUA TESTE',
            'numero' => '100',
            'bairro' => 'CENTRO',
            'cep' => '88000000',
            'ativo' => true,
        ]);
        $this->empresasCenarioNfce[] = (int) $empresa->id;

        $terminal = Terminal::query()->create([
            ...Terminal::defaultAttributes((int) $empresa->id),
            'empresa_id' => $empresa->id,
            'nome' => 'PDV-NFCE-'.$sufixo,
            'numero_logico_terminal' => 1,
            'serie' => '1',
            'numeracao_inicial' => 1,
            'usar_numero_inicial' => true,
            'pdv' => true,
            'ativo' => true,
            'eh_caixa' => true,
        ]);

        $relative = 'certificados/'.$empresa->id.'/teste-nfce.pfx';
        $senha = 'senha-teste-nfce';
        $this->certificadosCenarioNfce[] = $relative;

        if ($certificadoValido) {
            $this->gravarPfxTesteNfce($relative, $senha);
        } else {
            Storage::disk('local')->put($relative, 'pfx-invalido-para-teste');
        }

        $parametros = VendasParametro::forEmpresa((int) $empresa->id);
        $parametros->forceFill([
            'uf' => 'SC',
            'ambiente' => VendasParametro::AMBIENTE_HOMOLOGACAO,
            'serie' => '1',
            'numero' => 1,
            'id_token' => '1',
            'token' => 'FF1BFD3B-29D5-48F2-B472-5E76C281D283',
            'caminho_certificado' => $relative,
            'senha_certificado' => $senha,
        ])->save();

        $user = User::factory()->create(['empresa_id' => $empresa->id]);
        $sessao = PdvCaixaSessao::query()->create([
            'user_id' => $user->id,
            'empresa_id' => $empresa->id,
            'terminal_id' => $terminal->id,
            'valor_abertura' => 0,
            'aberto_em' => now(),
        ]);

        $product = Product::query()->create([
            'codigo' => 'NFCE-FALHA-'.$sufixo,
            'descricao' => 'PRODUTO CST '.$sufixo,
            'preco_venda' => 10,
            'estoque' => 5,
            'ativo' => true,
            'ncm' => '61091000',
            'csosn' => '102',
            'origem' => '0',
            'cst_saida' => $cstVazio ? '' : '07',
            'cst_cofins' => $cstVazio ? '' : '07',
        ]);
        $this->produtosCenarioNfce[] = (int) $product->id;

        $venda = PdvVenda::query()->create([
            'pdv_caixa_sessao_id' => $sessao->id,
            'user_id' => $user->id,
            'numero' => 1,
            'subtotal' => 10,
            'desconto' => 0,
            'acrescimo' => 0,
            'total' => 10,
            'forma_pagamento' => 'DINHEIRO',
            'fiscal' => true,
            'nfce_operacao' => PdvFinalizarOperacao::NFCE_TRANSMITIR,
            'situacao' => 'F',
            'fechado_em' => now(),
            'aberto_em' => now(),
        ]);

        PdvVendaItem::query()->create([
            'pdv_venda_id' => $venda->id,
            'product_id' => $product->id,
            'codigo' => $product->codigo,
            'descricao' => $product->descricao,
            'unidade' => 'UN',
            'quantidade' => 1,
            'preco_unitario' => 10,
            'desconto' => 0,
            'acrescimo' => 0,
            'total' => 10,
        ]);

        PdvVendaPagamento::query()->create([
            'pdv_venda_id' => $venda->id,
            'forma' => 'DINHEIRO',
            'valor' => 10,
        ]);

        session(['erp_empresa_id' => $empresa->id]);
        ErpContext::clearMemo();
        TerminalResolver::make()->remember($terminal);

        return [
            'empresa' => $empresa->fresh(),
            'parametros' => $parametros->fresh(),
            'terminal' => $terminal->fresh(),
            'venda' => $venda->fresh(['itens.product', 'pagamentos']),
            'product' => $product->fresh(),
        ];
    }

    protected function limparCenarioNfceFalhaPreTransmissao(): void
    {
        TerminalResolver::make()->forget();
        ErpContext::clearMemo();

        foreach ($this->certificadosCenarioNfce as $relative) {
            Storage::disk('local')->delete($relative);
        }
        $this->certificadosCenarioNfce = [];

        if ($this->empresasCenarioNfce === []) {
            return;
        }

        $seq = NfceTerminalSequencia::sequenciaConnectionName();
        foreach ($this->empresasCenarioNfce as $empresaId) {
            if ($empresaId <= 0 || $empresaId === 1) {
                continue;
            }

            DB::connection($seq)->table('nfce_numeros_usados')->where('empresa_id', $empresaId)->delete();
            DB::connection($seq)->table('nfce_numeracoes')->where('empresa_id', $empresaId)->delete();
            DB::connection($seq)->table('nfce_tentativas')->where('empresa_id', $empresaId)->delete();

            $vendaIds = DB::table('pdv_vendas')
                ->whereIn('pdv_caixa_sessao_id', function ($q) use ($empresaId): void {
                    $q->select('id')->from('pdv_caixa_sessoes')->where('empresa_id', $empresaId);
                })
                ->pluck('id')
                ->all();

            if ($vendaIds !== []) {
                DB::table('pdv_venda_nfce')->whereIn('pdv_venda_id', $vendaIds)->delete();
                DB::table('pdv_venda_itens')->whereIn('pdv_venda_id', $vendaIds)->delete();
                DB::table('pdv_venda_pagamentos')->whereIn('pdv_venda_id', $vendaIds)->delete();
                DB::table('pdv_vendas')->whereIn('id', $vendaIds)->delete();
            }

            DB::table('pdv_caixa_sessoes')->where('empresa_id', $empresaId)->delete();
            DB::table('terminais')->where('empresa_id', $empresaId)->delete();
            DB::table('vendas_parametros')->where('empresa_id', $empresaId)->delete();
            DB::table('users')->where('empresa_id', $empresaId)->delete();
            DB::table('empresas')->where('id', $empresaId)->delete();
        }

        if ($this->produtosCenarioNfce !== []) {
            DB::table('products')->whereIn('id', $this->produtosCenarioNfce)->delete();
        }

        $this->empresasCenarioNfce = [];
        $this->produtosCenarioNfce = [];
    }

    private function gravarPfxTesteNfce(string $relative, string $senha): void
    {
        $config = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
            'digest_alg' => 'sha256',
        ];
        $cnf = base_path('tools/php/extras/ssl/openssl.cnf');
        if (is_file($cnf)) {
            $config['config'] = $cnf;
        }

        $key = openssl_pkey_new($config);
        if ($key === false) {
            throw new \RuntimeException('Não foi possível gerar chave RSA de teste.');
        }

        $csr = openssl_csr_new([
            'countryName' => 'BR',
            'organizationName' => 'UNITEC TESTE',
            'commonName' => 'NFCE TESTE',
        ], $key, $config);
        if ($csr === false) {
            throw new \RuntimeException('Não foi possível gerar CSR de teste.');
        }

        $cert = openssl_csr_sign($csr, null, $key, 1, $config);
        if ($cert === false) {
            throw new \RuntimeException('Não foi possível assinar certificado de teste.');
        }

        $pfx = '';
        if (! openssl_pkcs12_export($cert, $pfx, $key, $senha, $config) || $pfx === '') {
            throw new \RuntimeException('Não foi possível exportar PFX de teste.');
        }

        Storage::disk('local')->put($relative, $pfx);
    }
}
