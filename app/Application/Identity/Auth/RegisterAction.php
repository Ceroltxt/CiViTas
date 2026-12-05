<?php

namespace App\Application\Identity\Auth;

use App\Events\Identity\FuncionarioRegistered;
use App\Models\Identity\Funcionario;
use App\Models\Organization\Departamento;
use Illuminate\Support\Facades\DB;

class RegisterAction
{
    /**
     * @return array{funcionario: Funcionario}
     */
    public function execute(
        string $nome,
        string $email,
        string $password,
        ?string $sobrenome = null,
        ?string $nomeDepartamento = null,
        ?string $cpf = null
    ): array {
        return DB::transaction(function () use ($nome, $email, $password, $sobrenome, $nomeDepartamento, $cpf) {
            $departamentoDefault = Departamento::query()->firstOrCreate([
                'nome_departamento' => $nomeDepartamento ?: 'Geral',
            ]);

            $parts = explode(' ', trim($nome), 2);
            $primeiroNome = $parts[0];
            $sobrenomeCalc = $sobrenome ?: ($parts[1] ?? '');

            $funcionario = Funcionario::query()->create([
                'nome' => $primeiroNome,
                'sobrenome' => $sobrenomeCalc,
                'email' => mb_strtolower(trim($email)),
                'CPF' => $cpf ?: null,
                'data_nascimento' => '2000-01-01',
                'pontos_totais' => 0,
                'senha' => $password,
                'ID_departamento' => $departamentoDefault->getKey(),
                'ID_cargo' => null,
            ]);

            DB::afterCommit(function () use ($funcionario) {
                FuncionarioRegistered::dispatch($funcionario);
            });

            return [
                'funcionario' => $funcionario->load(['departamento', 'cargo']),
            ];
        });
    }
}
