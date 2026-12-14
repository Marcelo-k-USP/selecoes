<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class UpdateTiposArquivoTables extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('arquivo_inscricao', function (Blueprint $table) {
            $table->string('tipo', 120)->change();
        });
        Schema::table('arquivo_matricula', function (Blueprint $table) {
            $table->string('tipo', 120)->change();
        });
        Schema::table('arquivo_selecao', function (Blueprint $table) {
            $table->string('tipo', 120)->change();
        });
        Schema::table('arquivo_solicitacaoisencaotaxa', function (Blueprint $table) {
            $table->string('tipo', 120)->change();
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('arquivo_inscricao', function (Blueprint $table) {
            $table->string('tipo', 100)->change();
        });
        Schema::table('arquivo_matricula', function (Blueprint $table) {
            $table->string('tipo', 100)->change();
        });
        Schema::table('arquivo_selecao', function (Blueprint $table) {
            $table->string('tipo', 100)->change();
        });
        Schema::table('arquivo_solicitacaoisencaotaxa', function (Blueprint $table) {
            $table->string('tipo', 100)->change();
        });
    }
}
