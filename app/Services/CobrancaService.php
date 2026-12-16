<?php

namespace App\Services;

use App\Models\Arquivo;

class CobrancaService
{
    protected BoletoService $boletoService;
    protected PixService $pixService;

    public function __construct(BoletoService $boletoService, PixService $pixService) {
        $this->boletoService = $boletoService;
        $this->pixService = $pixService;
    }

    public function gerarCobranca(object $objeto, string $classe_nome, ?string $disciplina_sigla = null, ?string $forma_pagamento = null)
    {
        $forma_pagamento = $forma_pagamento ?: (json_decode($objeto->extras, true)['forma_pagamento'] ?? 'Boleto');
        return $this->{strtolower($forma_pagamento) . 'Service'}->{'gerar' . $forma_pagamento}($objeto, $classe_nome, $disciplina_sigla);
    }

    public function situacaoCobranca(int $arquivo_id)
    {
        $arquivo = Arquivo::with('tipoarquivo')->find($arquivo_id);
        $forma_pagamento = str_starts_with($arquivo?->tipoarquivo?->nome ?? '', 'Pix') ? 'Pix' : 'Boleto';
        return $this->{strtolower($forma_pagamento) . 'Service'}->{'situacao' . $forma_pagamento}($arquivo_id);
    }
}
