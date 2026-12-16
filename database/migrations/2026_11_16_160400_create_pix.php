<?php

use App\Models\Categoria;
use App\Models\NivelPrograma;
use App\Models\TipoArquivo;
use App\Models\Vinculo;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreatePix extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        $now = now();

        Schema::table('vinculos', function (Blueprint $table) {
            $table->renameColumn('boleto_codigo_fonte_recurso', 'cobranca_codigo_fonte_recurso');
            $table->renameColumn('boleto_estrutura_hierarquica', 'cobranca_estrutura_hierarquica');
            $table->renameColumn('boleto_momento_envio', 'cobranca_momento_envio');
        });
        Schema::table('selecoes', function (Blueprint $table) {
            $table->renameColumn('boleto_valor', 'cobranca_valor');
            $table->dropColumn('boleto_texto');
        });

        DB::table('tiposarquivo')->where('nome', 'Boleto(s) de Pagamento')->update(['nome' => 'Boleto Bancário']);
        DB::table('arquivo_inscricao')->where('tipo', 'Boleto(s) de Pagamento')->update(['tipo' => 'Boleto Bancário']);
        DB::table('arquivo_matricula')->where('tipo', 'Boleto(s) de Pagamento')->update(['tipo' => 'Boleto Bancário']);

        DB::table('tiposarquivo')->where('nome', 'Boleto(s) de Pagamento - Disciplinas Removidas')->update(['nome' => 'Boleto Bancário - Disciplina Removida']);
        DB::table('arquivo_inscricao')->where('tipo', 'Boleto(s) de Pagamento - Disciplinas Removidas')->update(['tipo' => 'Boleto Bancário - Disciplina Removida']);
        DB::table('arquivo_matricula')->where('tipo', 'Boleto(s) de Pagamento - Disciplinas Removidas')->update(['tipo' => 'Boleto Bancário - Disciplina Removida']);

        DB::table('tiposarquivo')->insert([
            [ 'nome' => 'Pix'                      , 'classe_nome' => 'Inscrições', 'abreviacao' => 'Pix'         , 'editavel' => false, 'obrigatorio' => false, 'created_at' => $now, 'updated_at' => $now ],
            [ 'nome' => 'Pix - Disciplina Removida', 'classe_nome' => 'Inscrições', 'abreviacao' => 'PixDiscRemov', 'editavel' => false, 'obrigatorio' => false, 'created_at' => $now, 'updated_at' => $now ],
            [ 'nome' => 'Pix',                       'classe_nome' => 'Matrículas', 'abreviacao' => 'Pix'         , 'editavel' => false, 'obrigatorio' => false, 'created_at' => $now, 'updated_at' => $now ],
            [ 'nome' => 'Pix - Disciplina Removida', 'classe_nome' => 'Matrículas', 'abreviacao' => 'PixDiscRemov', 'editavel' => false, 'obrigatorio' => false, 'created_at' => $now, 'updated_at' => $now ],
        ]);
        $tiposarquivo = TipoArquivo::whereIn('nome', ['Pix', 'Pix - Disciplina Removida'])->whereIn('classe_nome', ['Inscrições', 'Matrículas'])->get();

        $vinculoIds = Vinculo::where('nome', 'Pós-Graduação')->pluck('id');
        $categoriaIds = Categoria::pluck('id');
        $nivelProgramaIds = NivelPrograma::pluck('id');
        foreach ($tiposarquivo as $tipoarquivo) {
            $tipoarquivo->vinculos()->attach($vinculoIds);
            $tipoarquivo->categorias()->attach($categoriaIds);
            if ($tipoarquivo->nome === 'Pix')
                $tipoarquivo->niveisprogramas()->attach($nivelProgramaIds);
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('vinculos', function (Blueprint $table) {
            $table->renameColumn('cobranca_codigo_fonte_recurso', 'boleto_codigo_fonte_recurso');
            $table->renameColumn('cobranca_estrutura_hierarquica', 'boleto_estrutura_hierarquica');
            $table->renameColumn('cobranca_momento_envio', 'boleto_momento_envio');
        });
        Schema::table('selecoes', function (Blueprint $table) {
            $table->renameColumn('cobranca_valor', 'boleto_valor');
            $table->string('boleto_texto')->nullable()->after('boleto_valor');
        });

        DB::table('tiposarquivo')->where('nome', 'Boleto Bancário')->update(['nome' => 'Boleto(s) de Pagamento']);
        DB::table('arquivo_inscricao')->where('tipo', 'Boleto Bancário')->update(['tipo' => 'Boleto(s) de Pagamento']);
        DB::table('arquivo_matricula')->where('tipo', 'Boleto Bancário')->update(['tipo' => 'Boleto(s) de Pagamento']);

        DB::table('tiposarquivo')->where('nome', 'Boleto Bancário - Disciplina Removida')->update(['nome' => 'Boleto(s) de Pagamento - Disciplinas Removidas']);
        DB::table('arquivo_inscricao')->where('tipo', 'Boleto Bancário - Disciplina Removida')->update(['tipo' => 'Boleto(s) de Pagamento - Disciplinas Removidas']);
        DB::table('arquivo_matricula')->where('tipo', 'Boleto Bancário - Disciplina Removida')->update(['tipo' => 'Boleto(s) de Pagamento - Disciplinas Removidas']);

        $tiposarquivo = TipoArquivo::whereIn('nome', ['Pix', 'Pix - Disciplina Removida'])->whereIn('classe_nome', ['Inscrições', 'Matrículas'])->get();
        foreach ($tiposarquivo as $tipoarquivo) {
            $tipoarquivo->vinculos()->detach();
            $tipoarquivo->categorias()->detach();
            $tipoarquivo->niveisprogramas()->detach();
            $tipoarquivo->delete();
        }
    }
}
