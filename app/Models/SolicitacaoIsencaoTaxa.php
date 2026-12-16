<?php

namespace App\Models;

use App\Jobs\AlertaCandidatoIncompletude;
use App\Observers\SolicitacaoIsencaoTaxaObserver;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class SolicitacaoIsencaoTaxa extends Model
{
    use HasFactory;

    # solicitações de isenção de taxa não segue convenção do laravel para nomes de tabela
    protected $table = 'solicitacoesisencaotaxa';

    protected $fillable = [
        'selecao_id',
    ];

    // uso no crud generico
    protected const fields = [
        [
            'name' => 'selecao_id',
            'label' => 'Seleção',
            'type' => 'hidden',
            'model' => 'Selecao',
            'data' => [],
        ],
    ];

    /**
     * The "booted" method of the model.
     *
     * @return void
     */
    protected static function booted()
    {
        SolicitacaoIsencaoTaxa::observe(SolicitacaoIsencaoTaxaObserver::class);
    }

    // uso no crud generico
    public static function getFields()
    {
        $fields = self::fields;
        foreach ($fields as &$field)
            if (substr($field['name'], -3) == '_id') {
                $class = '\\App\\Models\\' . $field['model'];
                $field['data'] = $class::allToSelect();
            }
        return $fields;
    }

    /**
     * lista de estados padrão
     */
    public static function estados()
    {
        return [
            'Aguardando Envio', 'Enviada',                                      // decorrem de ações do candidato
            'Em Avaliação', 'Aprovada', 'Rejeitada', 'Aprovada Após Recurso'    // decorrem de ações do setor responsável
        ];
    }

    /**
     * Valores possiveis para pivot do relacionamento com users
     */
    #
    public static function pessoaPapeis($formSelect = false)
    {
        if ($formSelect)
            return ['Autor' => 'Autor'];
        else
            return ['Autor'];
    }

    public function agendarTarefa()
    {
        // este método é invocado na criação de uma solicitação de isenção de taxa

        if ($this->selecao->fluxo_continuo) {
            // agenda job de alerta de solicitação de isenção de taxa não concluída
            $job_datahora = now()->addDays(7);
            if ($job_datahora < Carbon::parse($this->selecao->solicitacoesisencaotaxa_datahora_fim)->subHours(24))
                AlertaCandidatoIncompletude::dispatch($this->id, 'SolicitacaoIsencaoTaxa')->delay($job_datahora);
        }
    }

    /**
     * Retorna a contagem de solicitações de isenção de taxa por ano
     *
     * Se passar $selecao a contagem é somente da seleção, se não é de todo o sistema
     *
     * @param  \App\Models\Selecao $selecao
     * @return int
     */
    public static function contarSolicitacoesIsencaoTaxaPorAno(?Selecao $selecao = null)
    {
        return self::selectRaw('year(created_at) ano, count(*) count')
            ->where('selecao_id', $selecao->id)
            ->whereYear('created_at', '>=', date('Y') - 5) // ultimos 5 anos
            ->groupBy('ano')->get();
    }

    /**
     * Retorna a contagem de solicitações de isenção de taxa por mês de determinado ano
     *
     * Se passar $selecao a contagem é somente da seleção, se não é de todo o sistema
     *
     * Retorno em array sendo o 1o elemento correspondente à contagem de janeiro,
     * o segundo elemento é a contagem de fevereiro, e assim por diante.
     * o array de retorno, portanto, possui 12 elementos
     *
     * @param  int $ano
     * @param  \App\Models\Selecao $selecao
     * @return array
     */
    public static function contarSolicitacoesIsencaoTaxaPorMes(int $ano, ?Selecao $selecao = null)
    {
        $contagem = self::selectRaw('month(created_at) mes, count(*) count')
            ->where('selecao_id', $selecao->id)
            ->whereYear('created_at', $ano)
            ->groupBy('mes')->get();

        // vamos organizar em array por mês para facilitar a apresentação
        $ret = [];
        for ($i = 0; $i < 12; $i++) {
            $ret[] = $contagem->where('mes', $i + 1)->first()->count ?? '';
        }
        return $ret;
    }

    /**
     * Lista as solicitações de isenção de taxa autorizadas para o usuário
     *
     * Se perfiladmin mostra todas as solicitações de isenção de taxa
     * Se perfilusuario mostra as solicitações de isenção de taxa que ele está cadastrado como criador
     *
     * @return Collection
     */
    public static function listarSolicitacoesIsencaoTaxa()
    {
        switch (session('perfil')) {
            case 'admin':
                $solicitacoesisencaotaxa = self::with('selecao')->get();
                break;

            case 'gerente':
                $vinculosIds = Auth::user()->funcoes()->with('vinculos')->get()->pluck('vinculos.*.id')->flatten()->unique();
                if (Auth::user()->funcoes()
                        ->whereNull('user_funcao.programa_id')
                        ->whereIn('funcoes.grupo', ['Funcionários(as) do Setor', 'Coordenadores(as) do Setor'])
                        ->exists())
                    $solicitacoesisencaotaxa = self::with('selecao')->whereHas('selecao', function ($query) use ($vinculosIds) { $query->whereIn('vinculo_id', $vinculosIds); })->get();
                else{
                    $programasIds = Auth::user()->listarProgramasGerenciados()->pluck('id');
                    $solicitacoesisencaotaxa = self::with('selecao')->whereHas('selecao', function ($query) use ($programasIds, $vinculosIds) {
                        $query->whereIn('programa_id', $programasIds)->whereIn('vinculo_id', $vinculosIds);
                    })->get();
                }
                break;

            case 'docente':
                $vinculosIds = Auth::user()->funcoes()->with('vinculos')->get()->pluck('vinculos.*.id')->flatten()->unique();
                $programasIds = Auth::user()->listarProgramasGerenciadosFuncao('Docentes do Programa')->pluck('id');
                $solicitacoesisencaotaxa = self::with('selecao')->whereHas('selecao', function ($query) use ($programasIds, $vinculosIds) {
                    $query->whereIn('programa_id', $programasIds)->whereIn('vinculo_id', $vinculosIds);
                })->get();
                break;

            default:
                $solicitacoesisencaotaxa = Auth::user()->solicitacoesisencaotaxa()->with('selecao')->wherePivotIn('papel', ['Autor'])->get();
        }

        $ultimasSelecoesIds = Selecao::obterUltimasSelecoesIds('SolicitacaoIsencaoTaxa');
        $solicitacoesisencaotaxa->each(function ($solicitacaoisencaotaxa) use ($ultimasSelecoesIds) {
            $solicitacaoisencaotaxa->is_latest_selecoes = in_array($solicitacaoisencaotaxa->selecao_id, $ultimasSelecoesIds);
        });

        return $solicitacoesisencaotaxa;
    }

    public static function listarSolicitacoesIsencaoTaxaPorSelecao(Selecao $selecao, int $ano)
    {
        return self::where('selecao_id', $selecao->id)->whereYear('created_at', $ano)->get();
    }

    /**
     * Verifica se todos os arquivos requeridos da solicitação de isenção de taxa estão presentes
     */
    public function todosArquivosRequeridosPresentes()
    {
        // obtém os tipos de arquivo requeridos
        $tiposarquivo_requeridos = TipoArquivo::obterTiposArquivoObrigatorios($this, 'Solicitações de Isenção de Taxa');

        // obtém os tipos de arquivo da solicitação de isenção de taxa
        $arquivos_solicitacaoisencaotaxa = $this->arquivos->pluck('pivot.tipo')->countBy()->all();

        $todos_requeridos_presentes = function() use ($tiposarquivo_requeridos, $arquivos_solicitacaoisencaotaxa) {
            foreach ($tiposarquivo_requeridos as $tipoarquivo_requerido) {
                $tipo_nome = $tipoarquivo_requerido['nome'];
                $minimo_requerido = ($tipoarquivo_requerido['minimum_required'] ?? 1);
                if (!isset($arquivos_solicitacaoisencaotaxa[$tipo_nome]) || ($arquivos_solicitacaoisencaotaxa[$tipo_nome] < $minimo_requerido))
                    return false;
            }
            return true;
        };
        return $todos_requeridos_presentes();
    }

    /**
     * Retorna se o candidato com o CPF informado na seleção informada está isento de taxa
     *
     * @param  ?string             $cpf
     * @param  \App\Models\Selecao $selecao
     * @return bool
     */
    public static function aprovada(?string $cpf, Selecao $selecao)
    {
        if (empty($cpf))
            return false;

        return self::where('extras->cpf', $cpf)
                   ->where('selecao_id', $selecao->id)
                   ->where('estado', 'LIKE', 'Aprovada%')
                   ->exists();
    }

    /**
     * Mostra as pessoas que têm vínculo com a solicitação de isenção de taxa
     *
     * Se informado $pivot, retorna somente o primeiro usuário, senão retorna a lista completa
     *
     * @param  $pivot Papel da pessoa na solicitação de isenção de taxa (autor, null = todos)
     * @return App\Models\User|Collection
     */
    public function pessoas($pivot = null)
    {
        if ($pivot)
            return $this->users()->wherePivot('papel', $pivot)->first();
        else
            return $this->users()->withPivot('papel');
    }

    /**
     * uma solicitação de isenção de taxa se relaciona com uma seleção
     */
    public function selecao()
    {
        return $this->belongsTo(Selecao::class);
    }

    /**
     * uma solicitação de isenção de taxa se relaciona com n arquivos
     */
    public function arquivos()
    {
        return $this->belongsToMany('App\Models\Arquivo', 'arquivo_solicitacaoisencaotaxa', 'solicitacaoisencaotaxa_id', 'arquivo_id')->withPivot('tipo')->withTimestamps();    // se eu não especificar o nome do campo como solicitacaoisencaotaxa_id, o Laravel vai pensar que é solicitacao_isencao_taxa_id, e vai dar erro
    }

    /**
     * uma solicitação de isenção de taxa se relaciona com n users
     */
    public function users()
    {
        return $this->belongsToMany('App\Models\User', 'user_solicitacaoisencaotaxa', 'solicitacaoisencaotaxa_id', 'user_id')->withPivot('papel')->withTimestamps();    // se eu não especificar o nome do campo como solicitacaoisencaotaxa_id, o Laravel vai pensar que é solicitacao_isencao_taxa_id, e vai dar erro
    }
}
