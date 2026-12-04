<?php

declare(strict_types=1);

/**
 * Testes de ponta a ponta, em processo (sem servidor HTTP).
 * Usa o banco do .env.testing, que é APAGADO e recriado a cada execução.
 *
 *   php tests/run.php
 */

use Sam\Core\Db;
use Sam\Core\Fila;
use Sam\Core\Mailer;
use Sam\Core\Request;

putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = 'testing';
$raiz = dirname(__DIR__);
if (!is_file($raiz . '/.env.testing')) {
    fwrite(STDERR, "Crie o .env.testing (copie do .env.example com APP_ENV=testing, MAIL_DRIVER=array e um banco só para testes).\n");
    exit(1);
}
$app = require $raiz . '/bootstrap.php';
if (!Sam\Core\Env::testes()) {
    fwrite(STDERR, "Abortado: APP_ENV do .env.testing precisa ser 'testing'.\n");
    exit(1);
}

$php = escapeshellarg(PHP_BINARY);
$sam = escapeshellarg($raiz . '/bin/sam');
foreach (['migrate:fresh', 'seed'] as $cmd) {
    exec("{$php} {$sam} {$cmd} 2>&1", $saida, $codigo);
    if ($codigo !== 0) {
        fwrite(STDERR, "Falha em {$cmd}:\n" . implode("\n", $saida) . "\n");
        exit(1);
    }
}

// ------------------------------------------------------------------ harness
$falhas = 0;
$total = 0;
$ipSeq = 0;

/** @return array{0:int,1:mixed} [status, json] */
function api(string $metodo, string $caminho, array $corpo = [], ?string $token = null, array $query = [], array $arquivos = []): array
{
    global $app, $ipSeq;
    $headers = $token ? ['authorization' => "Bearer {$token}"] : [];
    $req = new Request($metodo, '/api/v1' . $caminho, $query, $corpo, $headers, $arquivos, '10.0.0.' . (($ipSeq % 200) + 1));
    $resp = $app->handle($req);
    return [$resp->status, $resp->json_decode()];
}

function login(string $email, string $senha = 'Senha@123', ?string $escola = null): string
{
    [$s, $j] = api('POST', '/auth/login', ['email' => $email, 'senha' => $senha] + ($escola ? ['escola' => $escola] : []));
    if ($s !== 200) {
        throw new RuntimeException("login {$email} falhou ({$s}): " . json_encode($j, JSON_UNESCAPED_UNICODE));
    }
    return $j['data']['token'];
}

/** Id da etapa padrão da escola demo pelo nível. */
function etapa(string $nivel): int
{
    return (int) Db::valor('SELECT id FROM etapas WHERE escola_id = 1 AND nivel = ?', [$nivel]);
}

function professor2(): int
{
    return (int) Db::valor("SELECT id FROM usuarios WHERE email = 'professor2@demo.local'");
}

function teste(string $nome, callable $fn): void
{
    global $falhas, $total;
    $total++;
    try {
        $fn();
        echo "  \033[32m✓\033[0m {$nome}\n";
    } catch (Throwable $e) {
        $falhas++;
        echo "  \033[31m✗ {$nome}\033[0m\n    " . str_replace("\n", "\n    ", $e->getMessage()) . "\n";
    }
}

function eq(mixed $esperado, mixed $obtido, string $msg = ''): void
{
    if ($esperado != $obtido) {
        throw new RuntimeException(($msg ? "{$msg}: " : '') . 'esperado ' . json_encode($esperado, JSON_UNESCAPED_UNICODE) . ', obtido ' . json_encode($obtido, JSON_UNESCAPED_UNICODE));
    }
}

function status(int $esperado, array $resp, string $msg = ''): mixed
{
    [$s, $j] = $resp;
    if ($s !== $esperado) {
        throw new RuntimeException(($msg ? "{$msg}: " : '') . "status {$s} (esperado {$esperado}) " . json_encode($j, JSON_UNESCAPED_UNICODE));
    }
    return $j['data'] ?? $j;
}

/** Processa a fila e devolve o último token de link enviado para o e-mail. */
function tokenDoEmail(string $email): string
{
    Fila::processar();
    foreach (array_reverse(Mailer::$enviados) as $m) {
        if ($m['para'] === $email && preg_match('/token=([A-Za-z0-9_\-]+)/', $m['texto'], $x)) {
            return $x[1];
        }
    }
    throw new RuntimeException("Nenhum link enviado para {$email}");
}

// ------------------------------------------------------------------ testes
echo "Autenticação\n";
$tDiretor = login('diretor@demo.local');
$tProf = login('professor@demo.local');
$tProf2 = login('professor2@demo.local');
$tAluno = login('aluno@demo.local');
$tAluno2 = login('aluno2@demo.local');
$tResp = login('responsavel@demo.local');
$tSec = login('secretaria@demo.local');
$tAdmin = login('admin@sam.local');

teste('rota de negócio sem token = 401', fn () => status(401, api('GET', '/alunos')));
teste('token inválido = 401', fn () => status(401, api('GET', '/me', [], 'xyz')));
teste('senha errada = 401 e não diz se o e-mail existe', function () {
    [$s1, $j1] = api('POST', '/auth/login', ['email' => 'diretor@demo.local', 'senha' => 'errada']);
    [$s2, $j2] = api('POST', '/auth/login', ['email' => 'ninguem@demo.local', 'senha' => 'errada']);
    eq(401, $s1);
    eq($j1['erro']['mensagem'], $j2['erro']['mensagem']);
});
teste('bloqueio após 5 tentativas erradas (429)', function () {
    for ($i = 0; $i < 5; $i++) {
        api('POST', '/auth/login', ['email' => 'alvo@demo.local', 'senha' => 'x']);
    }
    status(429, api('POST', '/auth/login', ['email' => 'alvo@demo.local', 'senha' => 'x']));
});
teste('GET /me traz papel e escola', function () use ($tProf) {
    $me = status(200, api('GET', '/me', [], $tProf));
    eq('professor', $me['papel'] ?? $me['vinculo']['papel'] ?? null);
});
teste('logout revoga o token', function () {
    $t = login('coordenador@demo.local');
    status(204, api('POST', '/auth/logout', [], $t));
    status(401, api('GET', '/me', [], $t));
});

echo "Onboarding (superadmin → escola → convite)\n";
$escolaB = null;
teste('superadmin cria escola e convida diretor; convite define a senha', function () use ($tAdmin, &$escolaB) {
    $escolaB = status(201, api('POST', '/plataforma/escolas', [
        'slug' => 'escola-b', 'nome' => 'Escola B', 'diretor' => ['nome' => 'Diretor B', 'email' => 'diretor@b.local'],
    ], $tAdmin));
    $token = tokenDoEmail('diretor@b.local');
    status(200, api('GET', "/convites/{$token}"));
    $sessao = status(201, api('POST', "/convites/{$token}/aceitar", ['senha' => 'OutraSenha@1', 'senha_confirmacao' => 'OutraSenha@1']));
    eq('diretor', $sessao['papel']);
    [$s] = api('POST', "/convites/{$token}/aceitar", ['senha' => 'OutraSenha@1', 'senha_confirmacao' => 'OutraSenha@1']);
    if ($s < 400 || $s >= 500) {
        throw new RuntimeException("convite reutilizado deveria falhar (obtido {$s})");
    }
});
teste('não-superadmin não acessa a plataforma', fn () => status(403, api('GET', '/plataforma/escolas', [], $tDiretor)));

echo "Isolamento entre escolas\n";
$tDirB = null;
teste('diretor da escola B não vê alunos da escola demo', function () use (&$tDirB) {
    $tDirB = login('diretor@b.local', 'OutraSenha@1');
    eq([], status(200, api('GET', '/alunos', [], $tDirB)));
    status(404, api('GET', '/alunos/1', [], $tDirB));
    status(404, api('GET', '/turmas/1', [], $tDirB));
});
teste('escola B não matricula aluno da escola demo em turma própria (FK composta)', function () use (&$tDirB) {
    $ano = status(201, api('POST', '/anos-letivos', ['ano' => (int) date('Y'), 'inicio' => date('Y') . '-02-01', 'fim' => date('Y') . '-12-20'], $tDirB));
    $etapas = status(200, api('GET', '/etapas', [], $tDirB));
    eq(4, count($etapas), 'escola nova nasce com as 4 etapas padrão');
    $turma = status(201, api('POST', '/turmas', ['ano_letivo_id' => $ano['id'], 'etapa_id' => $etapas[3]['id'], 'nome' => 'B1', 'turno' => 'tarde'], $tDirB));
    // etapa de outra escola é recusada
    status(422, api('POST', '/turmas', ['ano_letivo_id' => $ano['id'], 'etapa_id' => 1, 'nome' => 'B2', 'turno' => 'tarde'], $tDirB));
    [$s] = api('POST', '/matriculas', ['aluno_id' => 1, 'turma_id' => $turma['id']], $tDirB);
    if ($s < 400 || $s >= 500) {
        throw new RuntimeException("esperado 4xx, obtido {$s}");
    }
});

echo "Papéis e permissões\n";
teste('aluno não lista alunos', fn () => status(403, api('GET', '/alunos', [], $tAluno)));
teste('aluno não vê boletim de outro aluno', fn () => status(403, api('GET', '/boletim', [], $tAluno, ['aluno_id' => 2])) );
teste('responsável vê boletim do filho e não de outro', function () use ($tResp) {
    status(200, api('GET', '/boletim', [], $tResp, ['aluno_id' => 1]));
    [$s] = api('GET', '/boletim', [], $tResp, ['aluno_id' => 2]);
    if (!in_array($s, [403, 404], true)) {
        throw new RuntimeException("esperado 403/404, obtido {$s}");
    }
});
teste('professor não lança nota em oferta de outro professor', function () use ($tProf2) {
    // avaliação 1 é de Matemática (professor 1)
    status(403, api('PUT', '/avaliacoes/1/notas', ['notas' => [['aluno_id' => 1, 'valor' => 10]]], $tProf2));
});
teste('secretaria não pode criar diretor', function () use ($tSec) {
    status(403, api('POST', '/usuarios', ['nome' => 'Novo Diretor', 'email' => 'nd@demo.local', 'papel' => 'diretor'], $tSec));
});
teste('ninguém altera o próprio papel', function () use ($tDiretor) {
    $me = status(200, api('GET', '/me', [], $tDiretor));
    $uid = $me['id'] ?? $me['usuario']['id'];
    [$s] = api('PATCH', "/usuarios/{$uid}", ['papel' => 'professor'], $tDiretor);
    if ($s < 400) {
        throw new RuntimeException("alterou o próprio papel ({$s})");
    }
});
teste('PATCH /me ignora campos não permitidos (mass assignment)', function () use ($tAluno) {
    status(200, api('PATCH', '/me', ['nome' => 'Ana S. Souza', 'superadmin' => 1], $tAluno));
    eq(0, (int) Db::valor("SELECT superadmin FROM usuarios WHERE email = 'aluno@demo.local'"));
});

echo "Diário → boletim (visões)\n";
teste('boletim do aluno: média ponderada e frequência vindas das visões', function () use ($tAluno) {
    $b = status(200, api('GET', '/boletim', [], $tAluno));
    $mat = array_values(array_filter($b['disciplinas'], fn ($d) => $d['disciplina'] === 'Matemática'))[0];
    eq(8.0, (float) $mat['media_final'], 'média (8.5*2 + 7*1)/3');
    eq(100.0, (float) $mat['frequencia']);
});
teste('recuperação substitui a média do período quando maior', function () use ($tProf) {
    $av = status(201, api('POST', '/ofertas/1/avaliacoes', ['periodo_id' => 1, 'titulo' => 'Recuperação', 'tipo' => 'recuperacao', 'nota_maxima' => 10, 'data' => date('Y') . '-04-10'], $tProf));
    status(200, api('PUT', "/avaliacoes/{$av['id']}/notas", ['notas' => [['aluno_id' => 2, 'valor' => 7]]], $tProf));
    eq(7.0, (float) Db::valor('SELECT media_final FROM vw_boletim WHERE aluno_id = 2 AND oferta_id = 1'));
});
teste('nota acima do máximo é recusada pelo banco (422)', function () use ($tProf) {
    status(422, api('PUT', '/avaliacoes/1/notas', ['notas' => [['aluno_id' => 1, 'valor' => 11]]], $tProf));
});
teste('chamada corrigida não duplica (upsert)', function () use ($tProf) {
    status(200, api('PUT', '/aulas/1/chamada', ['presencas' => [['aluno_id' => 1, 'presente' => false], ['aluno_id' => 2, 'presente' => true], ['aluno_id' => 3, 'presente' => true]]], $tProf));
    status(200, api('PUT', '/aulas/1/chamada', ['presencas' => [['aluno_id' => 1, 'presente' => true], ['aluno_id' => 2, 'presente' => true], ['aluno_id' => 3, 'presente' => true]]], $tProf));
    eq(3, (int) Db::valor('SELECT COUNT(*) FROM frequencias WHERE aula_id = 1'));
});
teste('alunos em risco inclui o aluno com 50% de frequência', function () use ($tDiretor) {
    $lista = status(200, api('GET', '/relatorios/alunos-em-risco', [], $tDiretor));
    eq(true, in_array(2, array_column($lista['alunos'], 'aluno_id'), true));
});
teste('auditoria por trigger registra quem alterou a nota', function () {
    $linha = Db::first("SELECT usuario_id FROM audit_logs WHERE entidade = 'nota' ORDER BY id DESC LIMIT 1");
    eq((int) Db::valor("SELECT id FROM usuarios WHERE email = 'professor@demo.local'"), (int) $linha['usuario_id']);
});

echo "Fechamento de período (trigger)\n";
teste('período fechado bloqueia nota, aula e chamada (422 periodo_fechado)', function () use ($tDiretor, $tProf) {
    status(200, api('POST', '/periodos/1/fechar', [], $tDiretor));
    [$s, $j] = api('PUT', '/avaliacoes/1/notas', ['notas' => [['aluno_id' => 1, 'valor' => 9]]], $tProf);
    eq(422, $s);
    eq('periodo_fechado', $j['erro']['codigo']);
    // Mesmo SQL direto no banco é barrado.
    try {
        Db::executar('UPDATE notas SET valor = 10 WHERE avaliacao_id = 1 AND aluno_id = 1');
        throw new RuntimeException('UPDATE direto não foi bloqueado');
    } catch (PDOException $e) {
        eq(true, str_contains($e->getMessage(), 'PERIODO_FECHADO'));
    }
    status(200, api('POST', '/periodos/1/reabrir', [], $tDiretor));
    status(200, api('PUT', '/avaliacoes/1/notas', ['notas' => [['aluno_id' => 1, 'valor' => 9]]], $tProf));
});

echo "Etapas de ensino e formas de avaliar\n";
teste('fundamental anos iniciais: professor lança conceito, boletim mostra conceito', function () use ($tDiretor, $tProf2) {
    $turma = status(201, api('POST', '/turmas', ['ano_letivo_id' => 1, 'etapa_id' => etapa('fundamental_1'), 'nome' => '1º ano EF', 'turno' => 'tarde'], $tDiretor));
    // professora polivalente: duas disciplinas na mesma turma
    $of1 = status(201, api('POST', "/turmas/{$turma['id']}/ofertas", ['disciplina_id' => 1, 'professor_id' => professor2()], $tDiretor));
    status(201, api('POST', "/turmas/{$turma['id']}/ofertas", ['disciplina_id' => 2, 'professor_id' => professor2()], $tDiretor));
    $aluno = status(201, api('POST', '/alunos', ['nome' => 'Davi Rocha', 'data_nascimento' => (date('Y') - 6) . '-05-05', 'turma_id' => $turma['id']], $tDiretor));
    $av1 = status(201, api('POST', "/ofertas/{$of1['id']}/avaliacoes", ['periodo_id' => 1, 'titulo' => 'Leitura', 'nota_maxima' => 50, 'data' => date('Y') . '-03-10'], $tProf2));
    eq(10.0, $av1['nota_maxima'], 'conceito usa a escala da etapa');
    $av2 = status(201, api('POST', "/ofertas/{$of1['id']}/avaliacoes", ['periodo_id' => 1, 'titulo' => 'Escrita', 'data' => date('Y') . '-03-20'], $tProf2));
    [$s] = api('PUT', "/avaliacoes/{$av1['id']}/notas", ['notas' => [['aluno_id' => $aluno['id'], 'conceito' => 'Z']]], $tProf2);
    eq(422, $s, 'conceito fora da escala');
    $planilha = status(200, api('PUT', "/avaliacoes/{$av1['id']}/notas", ['notas' => [['aluno_id' => $aluno['id'], 'conceito' => 'a', 'valor' => 3]]], $tProf2));
    eq('A', $planilha['alunos'][0]['conceito']);
    eq(10.0, $planilha['alunos'][0]['valor'], 'valor vem da escala, não do que foi enviado');
    status(200, api('PUT', "/avaliacoes/{$av2['id']}/notas", ['notas' => [['aluno_id' => $aluno['id'], 'conceito' => 'C']]], $tProf2));
    $b = status(200, api('GET', '/boletim', [], $tDiretor, ['aluno_id' => $aluno['id']]));
    eq('conceito', $b['regras']['forma_avaliacao']);
    $mat = array_values(array_filter($b['disciplinas'], fn ($d) => $d['oferta_id'] === $of1['id']))[0];
    eq(8.0, $mat['media_final'], 'média de A (10) e C (6)');
    eq('B', $mat['conceito_final'], 'média 8 = B (mínimo 7)');
    eq('B', $mat['periodos'][0]['conceito']);
    [, $j] = api('PATCH', "/turmas/{$turma['id']}", ['etapa_id' => etapa('medio')], $tDiretor);
    eq('etapa_em_uso', $j['erro']['codigo'] ?? null, 'troca de etapa com avaliações');
});
teste('educação infantil: sem notas, parecer por período, aprovação só por frequência', function () use ($tDiretor, $tProf2) {
    $turma = status(201, api('POST', '/turmas', ['ano_letivo_id' => 1, 'etapa_id' => etapa('infantil'), 'nome' => 'Infantil II', 'turno' => 'manha'], $tDiretor));
    $of = status(201, api('POST', "/turmas/{$turma['id']}/ofertas", ['disciplina_id' => 3, 'professor_id' => professor2()], $tDiretor));
    $aluno = status(201, api('POST', '/alunos', ['nome' => 'Lia Prado', 'data_nascimento' => (date('Y') - 4) . '-02-02', 'turma_id' => $turma['id']], $tDiretor));
    [, $j] = api('POST', "/ofertas/{$of['id']}/avaliacoes", ['periodo_id' => 1, 'titulo' => 'Prova'], $tProf2);
    eq('etapa_por_parecer', $j['erro']['codigo'] ?? null);
    $texto = 'Participa das rodas de conversa e reconhece as cores primárias.';
    $p = status(200, api('PUT', "/turmas/{$turma['id']}/pareceres", ['periodo_id' => 1, 'pareceres' => [['aluno_id' => $aluno['id'], 'texto' => $texto]]], $tProf2));
    eq($texto, $p['alunos'][0]['texto']);
    status(200, api('PUT', "/turmas/{$turma['id']}/pareceres", ['periodo_id' => 1, 'oferta_id' => $of['id'], 'pareceres' => [['aluno_id' => $aluno['id'], 'texto' => 'Explora materiais com curiosidade.']]], $tProf2));
    $b = status(200, api('GET', '/boletim', [], $tDiretor, ['aluno_id' => $aluno['id']]));
    eq('parecer', $b['regras']['forma_avaliacao']);
    eq(60.0, $b['regras']['frequencia_minima']);
    eq($texto, $b['periodos'][0]['parecer_geral']);
    eq('Explora materiais com curiosidade.', $b['disciplinas'][0]['periodos'][0]['parecer']);
    eq(null, $b['disciplinas'][0]['media_final']);
    // professor de outra turma não escreve; aluno não lê a planilha da turma
    status(403, api('PUT', "/turmas/{$turma['id']}/pareceres", ['periodo_id' => 1, 'pareceres' => [['aluno_id' => $aluno['id'], 'texto' => 'x']]], login('professor@demo.local')));
    status(403, api('GET', "/turmas/{$turma['id']}/pareceres", [], login('aluno@demo.local'), ['periodo_id' => 1]));
});
teste('etapa por conceito exige escala coerente', function () use ($tDiretor) {
    status(422, api('POST', '/etapas', ['nome' => 'Técnico', 'nivel' => 'tecnico', 'forma_avaliacao' => 'conceito', 'conceitos' => [
        ['codigo' => 'S', 'descricao' => 'Suficiente', 'valor' => 10, 'minimo' => 6],
        ['codigo' => 'S', 'descricao' => 'Repetido', 'valor' => 3, 'minimo' => 2],
    ]], $tDiretor));
    $e = status(201, api('POST', '/etapas', ['nome' => 'Técnico', 'nivel' => 'tecnico', 'forma_avaliacao' => 'conceito', 'media_aprovacao' => 6, 'conceitos' => [
        ['codigo' => 'S', 'descricao' => 'Suficiente', 'valor' => 10, 'minimo' => 6],
        ['codigo' => 'I', 'descricao' => 'Insuficiente', 'valor' => 3, 'minimo' => 0],
    ]], $tDiretor));
    eq(['S', 'I'], array_column($e['conceitos'], 'codigo'));
    status(204, api('DELETE', "/etapas/{$e['id']}", [], $tDiretor));
});

echo "Enquetes\n";
teste('enquete: uma resposta por pessoa; resultados agregados', function () use ($tDiretor, $tAluno, $tAluno2) {
    $e = status(201, api('POST', '/enquetes', [
        'titulo' => 'Satisfação', 'anonima' => true, 'publico' => 'escola',
        'perguntas' => [
            ['enunciado' => 'Gosta da escola?', 'tipo' => 'unica', 'opcoes' => ['Sim', 'Não']],
            ['enunciado' => 'Nota de 1 a 5', 'tipo' => 'escala'],
        ],
    ], $tDiretor));
    status(201, api('POST', "/enquetes/{$e['id']}/respostas", ['respostas' => ['1' => 1, '2' => 5]], $tAluno));
    status(409, api('POST', "/enquetes/{$e['id']}/respostas", ['respostas' => ['1' => 2, '2' => 1]], $tAluno));
    status(201, api('POST', "/enquetes/{$e['id']}/respostas", ['respostas' => ['1' => 2, '2' => 3]], $tAluno2));
    status(422, api('POST', "/enquetes/{$e['id']}/respostas", ['respostas' => ['1' => 99, '2' => 3]], login('responsavel@demo.local')));
    $r = status(200, api('GET', "/enquetes/{$e['id']}/resultados", [], $tDiretor));
    eq(2, $r['total_respostas']);
    eq(4.0, (float) $r['perguntas'][1]['media']);
    eq(null, Db::valor('SELECT usuario_id FROM enquete_respostas WHERE enquete_id = ? LIMIT 1', [$e['id']]), 'anônima não guarda usuário');
});

echo "Secretaria\n";
teste('aluno pede declaração; secretaria defere; código valida publicamente', function () use ($tAluno, $tSec) {
    $s = status(201, api('POST', '/solicitacoes', ['tipo' => 'declaracao_matricula'], $tAluno));
    status(409, api('POST', '/solicitacoes', ['tipo' => 'declaracao_matricula'], $tAluno), 'pedido duplicado');
    $a = status(200, api('POST', "/solicitacoes/{$s['id']}/atender", ['acao' => 'deferir'], $tSec));
    eq('deferida', $a['status']);
    $v = status(200, api('GET', '/documentos/validar/' . $a['codigo_validacao']));
    eq(true, $v['valido']);
    eq('Ana S.', $v['aluno'], 'nome minimizado (cadastro do aluno: Ana Souza)');
    [$s404] = api('GET', '/documentos/validar/AAAA-BBBB-CCCC');
    eq(404, $s404);
    [$sp] = api('GET', "/documentos/{$s['id']}/pdf", [], $tAluno);
    eq(200, $sp);
});
teste('rematrícula: dentro da janela cria matrícula no ano seguinte ao deferir', function () use ($tResp, $tSec, $tDiretor) {
    $anoSeguinte = (int) Db::valor("SELECT id FROM anos_letivos WHERE escola_id = 1 AND status = 'planejamento'");
    $turma = status(201, api('POST', '/turmas', ['ano_letivo_id' => $anoSeguinte, 'etapa_id' => etapa('medio'), 'nome' => '2º A', 'turno' => 'manha'], $tDiretor));
    $s = status(201, api('POST', '/solicitacoes', ['tipo' => 'rematricula'], $tResp));
    status(409, api('POST', '/solicitacoes', ['tipo' => 'rematricula'], $tResp));
    status(200, api('POST', "/solicitacoes/{$s['id']}/atender", ['acao' => 'deferir', 'turma_id' => $turma['id']], $tSec));
    eq(1, (int) Db::valor("SELECT COUNT(*) FROM matriculas WHERE aluno_id = 1 AND ano_letivo_id = ? AND status = 'ativa'", [$anoSeguinte]));
});
teste('rematrícula fora da janela = 422 fora_do_prazo', function () use ($tAluno2) {
    Db::executar("UPDATE anos_letivos SET rematricula_fim = ? WHERE status = 'planejamento' AND escola_id = 1", [date('Y-m-d', strtotime('-1 day'))]);
    [$s, $j] = api('POST', '/solicitacoes', ['tipo' => 'rematricula'], $tAluno2);
    eq(422, $s);
    eq('fora_do_prazo', $j['erro']['codigo']);
});
teste('aluno não vê solicitação de outro aluno', function () use ($tAluno2) {
    status(404, api('GET', '/solicitacoes/1', [], $tAluno2));
});
teste('professor pode abrir chamado de suporte', function () use ($tProf) {
    status(201, api('POST', '/solicitacoes', ['tipo' => 'suporte', 'categoria' => 'problema_tecnico', 'assunto' => 'Projetor', 'descricao' => 'Sala 101'], $tProf));
});

echo "Comunicação\n";
teste('comunicado para turma: professor só publica em turma em que leciona', function () use ($tProf, $tDirB) {
    status(201, api('POST', '/comunicados', ['titulo' => 'Prova sexta', 'corpo' => 'Estudem.', 'publico' => 'turma', 'turma_id' => 1], $tProf));
});
teste('push: aparelho registrado recebe notificação do comunicado (FCM simulado)', function () use ($tAluno, $tProf) {
    $tokenFcm = str_repeat('fcmTokenDeTeste', 3);
    status(204, api('POST', '/me/dispositivos', ['token' => $tokenFcm, 'plataforma' => 'android'], $tAluno));
    status(204, api('POST', '/me/dispositivos', ['token' => $tokenFcm, 'plataforma' => 'android'], $tAluno), 'registro repetido não duplica');
    eq(1, (int) Db::valor('SELECT COUNT(*) FROM dispositivos'));
    Fila::processar(500); // esvazia avisos antigos da fila
    \Sam\Nuvem\Push::$enviados = [];
    status(201, api('POST', '/comunicados', ['titulo' => 'Aula extra', 'corpo' => 'Sábado.', 'publico' => 'turma', 'turma_id' => 1], $tProf));
    Fila::processar();
    eq(['Aula extra'], array_column(\Sam\Nuvem\Push::$enviados, 'titulo'));
    status(204, api('POST', '/me/dispositivos/remover', ['token' => $tokenFcm], $tAluno));
    eq(0, (int) Db::valor('SELECT COUNT(*) FROM dispositivos'));
});
teste('cabeçalhos de segurança e sem cache em resposta autenticada', function () use ($tAluno) {
    global $app;
    $r = $app->handle(new Request('GET', '/api/v1/me', [], [], ['authorization' => "Bearer {$tAluno}"]));
    eq('no-store', $r->headers['Cache-Control'] ?? null);
    eq(true, str_contains($r->headers['Content-Security-Policy'] ?? '', "default-src 'none'"));
});
teste('X-Forwarded-For forjado é ignorado sem TRUSTED_PROXY_HOPS', function () {
    $_SERVER['REMOTE_ADDR'] = '203.0.113.9';
    $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/api/v1/saude';
    eq('203.0.113.9', Request::fromGlobals()->ip);
    Sam\Core\Env::definir('TRUSTED_PROXY_HOPS', '1');
    eq('1.2.3.4', Request::fromGlobals()->ip);
    Sam\Core\Env::definir('TRUSTED_PROXY_HOPS', '0');
});
teste('chat: aluno conversa com professor da turma, mensagens em ordem', function () use ($tAluno, $tProf) {
    $profId = (int) Db::valor("SELECT id FROM usuarios WHERE email = 'professor@demo.local'");
    $c = status(201, api('POST', '/conversas', ['usuario_id' => $profId], $tAluno));
    status(201, api('POST', "/conversas/{$c['id']}/mensagens", ['texto' => 'Oi professor'], $tAluno));
    status(201, api('POST', "/conversas/{$c['id']}/mensagens", ['texto' => 'Olá!'], $tProf));
    $m = status(200, api('GET', "/conversas/{$c['id']}/mensagens", [], $tAluno));
    eq(['Oi professor', 'Olá!'], array_column($m, 'texto'));
});
teste('painel responde para cada papel', function () use ($tAluno, $tResp, $tProf, $tDiretor) {
    foreach ([$tAluno, $tResp, $tProf, $tDiretor] as $t) {
        status(200, api('GET', '/painel', [], $t));
    }
});

echo "Correções da auditoria de segurança\n";
teste('outra escola não vincula conta existente sem aceite nem vê os dados dela', function () use (&$tDirB) {
    $u = status(201, api('POST', '/usuarios', ['nome' => 'Qualquer', 'email' => 'professor@demo.local', 'papel' => 'professor'], $tDirB));
    eq(true, $u['aguardando_aceite'] ?? false);
    eq(null, $u['nome'], 'nome real não vaza');
    eq('convidado', Db::valor("SELECT v.status FROM vinculos v JOIN usuarios u ON u.id = v.usuario_id WHERE u.email = 'professor@demo.local' AND v.escola_id = 2"));
    // login do professor continua indo direto para a escola dele (o vínculo pendente não conta)
    eq(1, login('professor@demo.local') !== '' ? 1 : 0);
    status(422, api('PATCH', "/usuarios/{$u['id']}", ['nome' => 'Nome Trocado', 'email' => 'atacante@x.local'], $tDirB));
    eq('Paulo Professor', Db::valor("SELECT nome FROM usuarios WHERE email = 'professor@demo.local'"));
    status(404, api('GET', "/usuarios/{$u['id']}/foto", [], $tDirB));
    // aceite pelo link do e-mail: conta existente não troca a senha
    $token = tokenDoEmail('professor@demo.local');
    eq(true, status(200, api('GET', "/convites/{$token}"))['conta_existente']);
    status(201, api('POST', "/convites/{$token}/aceitar", []));
    login('professor@demo.local', 'Senha@123', 'escola-b');
});
teste('convite de uma escola não apaga o convite pendente de outra', function () use ($tDiretor, &$tDirB) {
    status(201, api('POST', '/usuarios', ['nome' => 'Nova Pessoa', 'email' => 'nova@x.local', 'papel' => 'secretaria'], $tDirB));
    status(201, api('POST', '/usuarios', ['nome' => 'Nova Pessoa', 'email' => 'nova@x.local', 'papel' => 'secretaria'], $tDiretor));
    eq(2, (int) Db::valor("SELECT COUNT(*) FROM tokens t JOIN usuarios u ON u.id = t.usuario_id WHERE u.email = 'nova@x.local' AND t.tipo = 'convite' AND t.usado_em IS NULL"));
});
teste('regras da etapa congelam depois de lançadas notas (422 regras_congeladas)', function () use ($tDiretor) {
    [$s, $j] = api('PATCH', '/etapas/' . etapa('medio'), ['nota_maxima' => 100], $tDiretor);
    eq(422, $s);
    eq('regras_congeladas', $j['erro']['codigo']);
    status(200, api('PATCH', '/etapas/' . etapa('medio'), ['nome' => 'Ensino Médio Regular'], $tDiretor), 'nome continua editável');
});
teste('e-mails enviados não ficam guardados na fila (links de convite/senha)', function () {
    Fila::processar(500);
    eq(0, (int) Db::valor("SELECT COUNT(*) FROM jobs WHERE concluido_em IS NOT NULL AND JSON_EXTRACT(payload, '$.texto') IS NOT NULL"));
});
teste('força bruta distribuída: conta bloqueia após 20 falhas vindas de IPs diferentes', function () {
    global $ipSeq;
    for ($i = 0; $i < 20; $i++) {
        $ipSeq++;
        api('POST', '/auth/login', ['email' => 'secretaria@demo.local', 'senha' => 'chute' . $i]);
    }
    $ipSeq++;
    status(429, api('POST', '/auth/login', ['email' => 'secretaria@demo.local', 'senha' => 'Senha@123']));
    Db::executar('DELETE FROM rate_limits');
    $ipSeq = 0;
});
teste('conta desativada responde igual a senha errada', function () {
    Db::executar("UPDATE usuarios SET ativo = 0 WHERE email = 'coordenador@demo.local'");
    [$s, $j] = api('POST', '/auth/login', ['email' => 'coordenador@demo.local', 'senha' => 'Senha@123']);
    Db::executar("UPDATE usuarios SET ativo = 1 WHERE email = 'coordenador@demo.local'");
    eq(401, $s);
    eq('E-mail ou senha incorretos.', $j['erro']['mensagem']);
});
teste('filtro com array na URL não gera erro 500', function () use ($tDiretor) {
    status(200, api('GET', '/usuarios', [], $tDiretor, ['papel' => ['x'], 'busca' => ['y']]));
});
teste('professor não cita aluno de outra turma em chamado de suporte', function () use ($tProf2, $tDiretor) {
    $outro = status(201, api('POST', '/alunos', ['nome' => 'Aluno Sem Turma', 'data_nascimento' => '2010-01-01'], $tDiretor));
    status(403, api('POST', '/solicitacoes', ['tipo' => 'suporte', 'assunto' => 'x', 'aluno_id' => $outro['id']], $tProf2));
});

echo "Encerramento do ano\n";
teste('encerrar ano grava resultados finais e conclui matrículas', function () use ($tDiretor) {
    $anoId = (int) Db::valor("SELECT id FROM anos_letivos WHERE escola_id = 1 AND status = 'em_andamento'");
    status(422, api('POST', "/anos-letivos/{$anoId}/encerrar", [], $tDiretor), 'períodos abertos');
    foreach (Db::select('SELECT id FROM periodos WHERE ano_letivo_id = ?', [$anoId]) as $p) {
        status(200, api('POST', "/periodos/{$p['id']}/fechar", [], $tDiretor));
    }
    status(200, api('POST', "/anos-letivos/{$anoId}/encerrar", [], $tDiretor));
    // 3 alunos x 3 disciplinas (médio) + Davi x 2 (fundamental, conceito) + Lia x 1 (infantil, parecer)
    eq(12, (int) Db::valor('SELECT COUNT(*) FROM resultados_finais WHERE ano_letivo_id = ?', [$anoId]));
    eq('B', Db::valor("SELECT r.conceito_final FROM resultados_finais r JOIN alunos a ON a.id = r.aluno_id WHERE a.nome = 'Davi Rocha' AND r.media_final IS NOT NULL"));
    eq(['parecer', 'aprovado'], array_values(Db::first("SELECT r.forma_avaliacao, r.situacao FROM resultados_finais r JOIN alunos a ON a.id = r.aluno_id WHERE a.nome = 'Lia Prado'")));
    eq('aprovado', Db::valor("SELECT situacao FROM resultados_finais WHERE aluno_id = 3 LIMIT 1"));
    eq(0, (int) Db::valor("SELECT COUNT(*) FROM matriculas WHERE ano_letivo_id = ? AND status = 'ativa'", [$anoId]));
});

echo "\n" . ($falhas ? "\033[31m{$falhas} de {$total} testes falharam.\033[0m" : "\033[32mTodos os {$total} testes passaram.\033[0m") . "\n";
exit($falhas ? 1 : 0);
