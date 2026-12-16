<?php

namespace App\Services;

use App\Models\Arquivo;
use App\Models\TipoArquivo;
use App\Utils\ClasseUtils;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Uspdev\Pix;

class PixService
{
    public function gerarPix(object $objeto, string $classe_nome, ?string $disciplina_sigla = null)
    {
        $extras = json_decode($objeto->extras, true);
        $cpf = str_replace(['-', '.'], '', $extras['cpf']);    // a lei 14.534/2023 estabeleceu que estrangeiros devem possuir CPF para cursar pós-graduação

        $pix = new Pix(config('selecoes.ws_pix_usuario'), config('selecoes.ws_pix_senha'));
        $data = array(
            'tipoPessoa' => 'PF',
            'docPesOrg' => $cpf,
            'nomPesOrg' => $extras['nome'],
            'valor' => $objeto->selecao->cobranca_valor,
            'infoCobranca' => ($objeto->selecao->exigeDisciplinas() ?
                ($objeto->selecao->fazInscricoes() ? 'Inscrição' : 'Matrícula') . ' para Aluno Especial - Disciplina ' . $disciplina_sigla :
                (!$objeto->selecao->exigePrograma() || $objeto->selecao->fazInscricoes() ? 'Inscrição para o Processo Seletivo ' . $objeto->selecao->nome : 'Matrícula para o Programa ' . $objeto->selecao->programa?->nomeCompleto())),
            'emailPesOrg' => $extras['e_mail'],
            'codigoFonteRecurso' => $objeto->selecao->vinculo->cobranca_codigo_fonte_recurso,
            'codigoUnidadeDespesa' => config('replicado.codundclg'),
            'estruturaHierarquica' => $objeto->selecao->vinculo->cobranca_estrutura_hierarquica,
        );

        try {
            config('app.debug') && Log::info('Gerando pix para o CPF ' . $extras['cpf'] . '...');

            $gerar = $pix->gerar($data);
            if ($gerar['status']) {
                $id = $gerar['value']['idfpix'];
                $qrCode = $gerar['value']['qrCode'];
                $qrCodeImgBase64 = $gerar['value']['qrCodeImgBase64'];

                // loga situação da geração do pix
                config('app.debug') && Log::info('$pix->situacao(' . $id . '): ' . json_encode($pix->situacao($id)));

                // marca que a cobrança foi gerada
                $objeto->cobrancaFoiGerada = true;

                // grava o pix como um dos arquivos da inscrição/matrícula, para o candidato poder acessar no site
                $arquivo_caminho = './arquivos/' . $objeto->created_at->year . '/' . uniqid() . Str::random(27) . '.pdf';
                $html = '<div style="text-align: center; font-family: sans-serif;">' .
                            '<h3>Pagamento via Pix</h3>' .
                            '<img src="' . (str_starts_with($qrCodeImgBase64, 'data:image') ? $qrCodeImgBase64 : 'data:image/png;base64,' . $qrCodeImgBase64) . '" style="width: 220px; height: 220px;" />' .
                            '<p><strong>Pix Copia e Cola:</strong></p>' .
                            '<p style="word-break: break-all; font-size: 12px; background: #f4f4f4; padding: 10px;">' . $qrCode . '</p>' .
                        '</div>';
                $arquivo_conteudo = Pdf::loadHTML($html)->output();
                Storage::put($arquivo_caminho, $arquivo_conteudo);

                // grava informações do arquivo no banco de dados
                $arquivo = new Arquivo;
                $arquivo->user_id = Auth::user()->id;
                $arquivo->nome_original = ClasseUtils::obterClasseNomeAbreviada($classe_nome) . $objeto->id . '_Pix_' . (is_null($disciplina_sigla) ? '' : strtoupper($disciplina_sigla) . '_') . formatarDataHoraAtualComMilissegundos() . '.pdf';
                $arquivo->caminho = $arquivo_caminho;
                $arquivo->mimeType = 'application/pdf';
                $arquivo->tipoarquivo_id = TipoArquivo::where('classe_nome', ClasseUtils::obterClasseNomePluralAcentuado($classe_nome))->where('nome', 'Pix')->first()->id;
                $arquivo->extras = json_encode(['pix' => ['id' => $id]]);
                $arquivo->save();
                $arquivo->{ ClasseUtils::obterClasseNomePlural($classe_nome) }()->attach($objeto->id, [
                    'tipo' => 'Pix',
                    'disciplina' => $disciplina_sigla
                ]);

                // retorna o conteúdo do PDF
                return ['nome_original' => $arquivo->nome_original, 'conteudo' => base64_encode($arquivo_conteudo)];
            } else {
                Log::info('Erro ao gerar pix... $gerar[\'value\']: ' . $gerar['value']);
                return ['nome_original' => '', 'conteudo' => ''];
            }

        } catch (Exception $e) {
            Log::info('Erro ao gerar pix... $e->getMessage(): ' . $e->getMessage());
            return ['nome_original' => '', 'conteudo' => ''];
        }
    }

    public function situacaoPix(int $arquivo_id)
    {
        $arquivo = Arquivo::find($arquivo_id);
        $arquivo_extras = json_decode($arquivo?->extras, true);
        $codigoIDPix = $arquivo_extras['pix']['id'] ?? null;
        if (is_null($codigoIDPix))
            return '';

        $pix = new Pix(config('selecoes.ws_pix_usuario'), config('selecoes.ws_pix_senha'));

        try {
            config('app.debug') && Log::info('Obtendo situação do pix ' . $codigoIDPix . '...');

            $situacao = $pix->situacao($codigoIDPix);
            if ($situacao['status'])
                return $situacao['value']['situacao'];
            else {
                Log::info('Erro ao obter situação do pix... $situacao[\'value\']: ' . $situacao['value']);
                return '';
            }

        } catch (Exception $e) {
            Log::info('Erro ao obter situação do pix... $e->getMessage(): ' . $e->getMessage());
            return '';
        }
    }
}
