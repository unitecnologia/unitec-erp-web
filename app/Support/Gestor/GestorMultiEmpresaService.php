<?php

namespace App\Support\Gestor;

use App\Models\Empresa;
use App\Models\GestorServidor;
use App\Support\Erp\RequestOrigin;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

final class GestorMultiEmpresaService
{
    public const CACHE_KEY_ATIVOS = 'gestor.servidores.ativos.v1';

    public const SESSION_HUB_RETURN = 'gestor_hub_return_url';

    private static ?bool $tabelaExiste = null;

    /**
     * @var Collection<int, GestorServidor>|null
     */
    private ?Collection $memoAtivos = null;

    public function tabelaDisponivel(): bool
    {
        if (self::$tabelaExiste !== null) {
            return self::$tabelaExiste;
        }

        try {
            self::$tabelaExiste = Schema::hasTable('gestor_servidores');
        } catch (\Throwable) {
            self::$tabelaExiste = false;
        }

        return self::$tabelaExiste;
    }

    public function limparCache(): void
    {
        $this->memoAtivos = null;
        Cache::forget(self::CACHE_KEY_ATIVOS);
    }

    /**
     * @return Collection<int, GestorServidor>
     */
    public function servidoresAtivos(): Collection
    {
        if ($this->memoAtivos !== null) {
            return $this->memoAtivos;
        }

        if (! $this->tabelaDisponivel()) {
            return $this->memoAtivos = collect();
        }

        $rows = Cache::remember(self::CACHE_KEY_ATIVOS, 300, static function (): array {
            return GestorServidor::query()
                ->where('ativo', true)
                ->orderBy('ordem')
                ->orderBy('nome')
                ->get(['id', 'nome', 'cnpj', 'url_gestor', 'ordem', 'ativo'])
                ->map(static fn (GestorServidor $s): array => $s->only(['id', 'nome', 'cnpj', 'url_gestor', 'ordem', 'ativo']))
                ->all();
        });

        return $this->memoAtivos = collect($rows)->map(static function (array $row): GestorServidor {
            $model = new GestorServidor();
            $model->forceFill($row);
            $model->exists = true;

            return $model;
        });
    }

    /**
     * @return Collection<int, GestorServidor>
     */
    public function todosServidores(): Collection
    {
        if (! $this->tabelaDisponivel()) {
            return collect();
        }

        return GestorServidor::query()
            ->orderBy('ordem')
            ->orderBy('nome')
            ->get();
    }

    /**
     * Retorna true somente quando há múltiplos servidores configurados
     * (2+ servidores ativos ou ao menos 1 servidor apontando para outro host).
     * Clientes com apenas uma empresa não veem alteração alguma.
     */
    public function possuiMultiServidores(?Request $request = null): bool
    {
        $ativos = $this->servidoresAtivos();

        if ($ativos->count() >= 2) {
            return true;
        }

        if ($ativos->count() === 1) {
            /** @var GestorServidor $unico */
            $unico = $ativos->first();

            return ! $this->isServidorAtual($unico, $request);
        }

        return false;
    }

    public function origemAtual(?Request $request = null): string
    {
        $req = $request ?? request();
        $origin = $req instanceof Request ? RequestOrigin::resolve($req) : null;

        if (is_string($origin) && $origin !== '') {
            return rtrim($origin, '/');
        }

        return rtrim((string) url('/'), '/');
    }

    public function hubUrlAtual(?Request $request = null): string
    {
        return $this->origemAtual($request).'/gestor/hub';
    }

    public function isServidorAtual(GestorServidor $servidor, ?Request $request = null): bool
    {
        $srvOrigin = $this->extrairOrigem((string) $servidor->url_gestor);
        $curOrigin = $this->extrairOrigem($this->origemAtual($request));

        return $srvOrigin !== null && $curOrigin !== null && $srvOrigin === $curOrigin;
    }

    /**
     * Monta o link de acesso ao Gestor do servidor escolhido.
     * - Mesmo servidor: navega localmente para /gestor (rápido no PWA).
     * - Servidor remoto: abre a URL própria do servidor (autenticação independente)
     *   levando ?hub=<url_do_hub> para permitir retorno em 1 toque.
     */
    public function montarUrlAcesso(GestorServidor $servidor, ?string $hubReturnUrl = null, ?Request $request = null): string
    {
        if ($this->isServidorAtual($servidor, $request)) {
            return '/gestor';
        }

        $destino = (string) $servidor->url_gestor;
        $hub = self::validarHubReturnUrl($hubReturnUrl ?? $this->hubUrlAtual($request));

        if ($hub === null) {
            return $destino;
        }

        $sep = str_contains($destino, '?') ? '&' : '?';

        return $destino.$sep.'hub='.rawurlencode($hub);
    }

    /**
     * Lista pronta para renderizar no Hub e no seletor rápido.
     *
     * @return list<array{id: int, nome: string, cnpj: string, host: string, url_gestor: string, url_acesso: string, atual: bool}>
     */
    public function opcoesParaUi(?Request $request = null): array
    {
        $hubUrl = $this->hubUrlAtual($request);

        return $this->servidoresAtivos()
            ->map(function (GestorServidor $servidor) use ($hubUrl, $request): array {
                $atual = $this->isServidorAtual($servidor, $request);

                return [
                    'id' => (int) $servidor->id,
                    'nome' => (string) $servidor->nome,
                    'cnpj' => (string) (GestorServidor::formatarCnpj($servidor->cnpj) ?? ''),
                    'host' => $servidor->hostLabel(),
                    'url_gestor' => (string) $servidor->url_gestor,
                    'url_acesso' => $this->montarUrlAcesso($servidor, $hubUrl, $request),
                    'atual' => $atual,
                ];
            })
            ->values()
            ->all();
    }

    public static function validarHubReturnUrl(?string $url): ?string
    {
        $raw = trim((string) $url);

        if ($raw === '' || strlen($raw) > 300 || preg_match('/[\r\n\t\s]/', $raw) === 1) {
            return null;
        }

        $parts = parse_url($raw);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        if (! in_array($path, ['/gestor/hub', '/gestor/empresas', '/gestor'], true)) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portSuffix = ($port !== null && ! $defaultPort) ? ':'.$port : '';

        return $scheme.'://'.$host.$portSuffix.$path;
    }

    public function capturarHubReturnDaRequest(?Request $request = null): ?string
    {
        $req = $request ?? request();
        if (! $req instanceof Request) {
            return null;
        }

        $param = $req->query('hub');
        if (is_string($param) && trim($param) !== '') {
            $valid = self::validarHubReturnUrl($param);
            if ($valid !== null) {
                // Só guarda como retorno remoto se apontar para outra origem;
                // na própria origem o Hub já é local (/gestor/hub).
                $hubOrigin = $this->extrairOrigem($valid);
                $curOrigin = $this->extrairOrigem($this->origemAtual($req));

                if ($hubOrigin !== null && $hubOrigin !== $curOrigin) {
                    session([self::SESSION_HUB_RETURN => $valid]);

                    return $valid;
                }
            }
        }

        return $this->hubReturnUrlRemoto($req);
    }

    public function hubReturnUrlRemoto(?Request $request = null): ?string
    {
        $saved = session(self::SESSION_HUB_RETURN);
        $valid = is_string($saved) ? self::validarHubReturnUrl($saved) : null;

        if ($valid === null) {
            return null;
        }

        $hubOrigin = $this->extrairOrigem($valid);
        $curOrigin = $this->extrairOrigem($this->origemAtual($request));

        if ($hubOrigin === null || $hubOrigin === $curOrigin) {
            return null;
        }

        return $valid;
    }

    /**
     * @return array{nome: string, cnpj: string, url_gestor: string}
     */
    public function dadosEmpresaAtualParaSugestao(?int $empresaId = null, ?Request $request = null): array
    {
        $empresa = $empresaId && $empresaId > 0
            ? Empresa::query()->find($empresaId)
            : Empresa::query()->where('ativo', true)->orderBy('id')->first();

        $nome = '';
        $cnpj = '';
        $urlPublica = '';

        if ($empresa instanceof Empresa) {
            $nome = trim((string) ($empresa->fantasia ?: $empresa->nome ?: $empresa->razao_social ?: ''));
            $cnpj = (string) (GestorServidor::formatarCnpj($empresa->cnpj) ?? '');
            $paramUrl = trim((string) ($empresa->param_gestor_public_url ?? ''));
            if ($paramUrl !== '' && ! str_contains(strtolower($paramUrl), 'sua-loja.unierp.uk')) {
                $urlPublica = GestorServidor::normalizarUrlGestor($paramUrl) ?? '';
            }
        }

        if ($urlPublica === '') {
            $urlPublica = $this->origemAtual($request).'/gestor';
        }

        return [
            'nome' => $nome,
            'cnpj' => $cnpj,
            'url_gestor' => $urlPublica,
        ];
    }

    private function extrairOrigem(string $url): ?string
    {
        $parts = parse_url(trim($url));
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));

        if ($scheme === '' || $host === '') {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portSuffix = ($port !== null && ! $defaultPort) ? ':'.$port : '';

        return $scheme.'://'.$host.$portSuffix;
    }
}
