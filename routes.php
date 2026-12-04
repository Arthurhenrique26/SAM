<?php

declare(strict_types=1);

use Sam\Core\Router;
use Sam\Modules\Academico\AnoLetivoController;
use Sam\Modules\Academico\CursoController;
use Sam\Modules\Academico\DisciplinaController;
use Sam\Modules\Academico\EtapaController;
use Sam\Modules\Academico\TurmaController;
use Sam\Modules\Auth\AuthController;
use Sam\Modules\Comunicacao\ChatController;
use Sam\Modules\Comunicacao\ComunicadoController;
use Sam\Modules\Comunicacao\EnqueteController;
use Sam\Modules\Comunicacao\EventoController;
use Sam\Modules\Comunicacao\NotificacaoController;
use Sam\Modules\Diario\AulaController;
use Sam\Modules\Diario\AvaliacaoController;
use Sam\Modules\Diario\BoletimController;
use Sam\Modules\Diario\ParecerController;
use Sam\Modules\Ensino\AtividadeController;
use Sam\Modules\Ensino\MaterialController;
use Sam\Modules\Escola\AuditoriaController;
use Sam\Modules\Escola\EscolaController;
use Sam\Modules\Me\DispositivoController;
use Sam\Modules\Me\MeController;
use Sam\Modules\Painel\PainelController;
use Sam\Modules\Painel\RelatorioController;
use Sam\Modules\Pessoas\AlunoController;
use Sam\Modules\Pessoas\MatriculaController;
use Sam\Modules\Pessoas\UsuarioController;
use Sam\Modules\Plataforma\EscolaPlataformaController;
use Sam\Modules\Secretaria\DocumentoController;
use Sam\Modules\Secretaria\InformacaoController;
use Sam\Modules\Secretaria\SolicitacaoController;

/*
 * Mapa da API. Convenções:
 * - Toda rota de negócio passa por 'auth' (token) e 'escola' (tenant do token).
 * - 'papel:...' restringe por papel; regras finas (ex.: professor só na própria
 *   turma) ficam nos controllers, via Sam\Dominio\Acesso.
 */
return function (Router $r): void {
    $DIRETOR = 'papel:diretor';
    $GESTAO = 'papel:diretor,coordenador';
    $EQUIPE = 'papel:diretor,coordenador,secretaria';
    $EQUIPE_PROF = 'papel:diretor,coordenador,secretaria,professor';
    $DOCENTE = 'papel:diretor,coordenador,professor';

    $r->grupo('/api/v1', [], function (Router $r) use ($DIRETOR, $GESTAO, $EQUIPE, $EQUIPE_PROF, $DOCENTE) {

        // ---------- Público ----------
        $r->get('/saude', [EscolaController::class, 'saude']);
        $r->post('/auth/login', [AuthController::class, 'login']);
        $r->post('/auth/esqueci-senha', [AuthController::class, 'esqueciSenha']);
        $r->post('/auth/redefinir-senha', [AuthController::class, 'redefinirSenha']);
        $r->get('/convites/{token}', [AuthController::class, 'verConvite']);
        $r->post('/convites/{token}/aceitar', [AuthController::class, 'aceitarConvite']);
        $r->get('/documentos/validar/{codigo}', [DocumentoController::class, 'validar']);

        // ---------- Qualquer sessão autenticada ----------
        $r->grupo('', ['auth'], function (Router $r) {
            $r->post('/auth/logout', [AuthController::class, 'logout']);
            $r->post('/auth/logout-todos', [AuthController::class, 'logoutTodos']);
            $r->post('/auth/trocar-escola', [AuthController::class, 'trocarEscola']);

            $r->get('/me', [MeController::class, 'mostrar']);
            $r->patch('/me', [MeController::class, 'atualizar']);
            $r->put('/me/senha', [MeController::class, 'trocarSenha']);
            $r->get('/me/escolas', [MeController::class, 'escolas']);
            $r->post('/me/dispositivos', [DispositivoController::class, 'registrar']);
            $r->post('/me/dispositivos/remover', [DispositivoController::class, 'remover']);

            // Plataforma (superadmin): onboarding e gestão de escolas
            $r->grupo('/plataforma', ['superadmin'], function (Router $r) {
                $r->get('/escolas', [EscolaPlataformaController::class, 'listar']);
                $r->post('/escolas', [EscolaPlataformaController::class, 'criar']);
                $r->get('/escolas/{id}', [EscolaPlataformaController::class, 'mostrar']);
                $r->patch('/escolas/{id}', [EscolaPlataformaController::class, 'atualizar']);
                $r->post('/escolas/{id}/diretores', [EscolaPlataformaController::class, 'convidarDiretor']);
            });
        });

        // ---------- Escola (tenant) ----------
        $r->grupo('', ['auth', 'escola'], function (Router $r) use ($DIRETOR, $GESTAO, $EQUIPE, $EQUIPE_PROF, $DOCENTE) {

            // Perfil (foto ligada à escola)
            $r->post('/me/foto', [MeController::class, 'enviarFoto']);
            $r->get('/me/foto', [MeController::class, 'foto']);
            $r->delete('/me/foto', [MeController::class, 'removerFoto']);

            // Escola e auditoria
            $r->get('/escola', [EscolaController::class, 'mostrar']);
            $r->patch('/escola', [EscolaController::class, 'atualizar'], [$DIRETOR]);
            $r->get('/auditoria', [AuditoriaController::class, 'listar'], [$DIRETOR]);

            // Anos letivos e períodos (regras de avaliação ficam no ano letivo)
            $r->get('/anos-letivos', [AnoLetivoController::class, 'listar']);
            $r->post('/anos-letivos', [AnoLetivoController::class, 'criar'], [$GESTAO]);
            $r->get('/anos-letivos/{id}', [AnoLetivoController::class, 'mostrar']);
            $r->patch('/anos-letivos/{id}', [AnoLetivoController::class, 'atualizar'], [$GESTAO]);
            $r->post('/anos-letivos/{id}/encerrar', [AnoLetivoController::class, 'encerrar'], [$DIRETOR]);
            $r->get('/anos-letivos/{id}/periodos', [AnoLetivoController::class, 'periodos']);
            $r->post('/anos-letivos/{id}/periodos', [AnoLetivoController::class, 'criarPeriodo'], [$GESTAO]);
            $r->patch('/periodos/{id}', [AnoLetivoController::class, 'atualizarPeriodo'], [$GESTAO]);
            $r->delete('/periodos/{id}', [AnoLetivoController::class, 'removerPeriodo'], [$GESTAO]);
            $r->post('/periodos/{id}/fechar', [AnoLetivoController::class, 'fecharPeriodo'], [$GESTAO]);
            $r->post('/periodos/{id}/reabrir', [AnoLetivoController::class, 'reabrirPeriodo'], [$DIRETOR]);

            // Etapas de ensino e formas de avaliar (nota, conceito, parecer)
            $r->get('/etapas', [EtapaController::class, 'listar']);
            $r->post('/etapas', [EtapaController::class, 'criar'], [$GESTAO]);
            $r->get('/etapas/{id}', [EtapaController::class, 'mostrar']);
            $r->patch('/etapas/{id}', [EtapaController::class, 'atualizar'], [$GESTAO]);
            $r->delete('/etapas/{id}', [EtapaController::class, 'remover'], [$GESTAO]);

            // Cursos e matriz curricular
            $r->get('/cursos', [CursoController::class, 'listar']);
            $r->post('/cursos', [CursoController::class, 'criar'], [$GESTAO]);
            $r->get('/cursos/{id}', [CursoController::class, 'mostrar']);
            $r->patch('/cursos/{id}', [CursoController::class, 'atualizar'], [$GESTAO]);
            $r->delete('/cursos/{id}', [CursoController::class, 'remover'], [$GESTAO]);
            $r->post('/cursos/{id}/imagem', [CursoController::class, 'enviarImagem'], [$GESTAO]);
            $r->get('/cursos/{id}/imagem', [CursoController::class, 'imagem']);
            $r->put('/cursos/{id}/disciplinas', [CursoController::class, 'definirMatriz'], [$GESTAO]);

            // Disciplinas
            $r->get('/disciplinas', [DisciplinaController::class, 'listar']);
            $r->post('/disciplinas', [DisciplinaController::class, 'criar'], [$GESTAO]);
            $r->patch('/disciplinas/{id}', [DisciplinaController::class, 'atualizar'], [$GESTAO]);
            $r->delete('/disciplinas/{id}', [DisciplinaController::class, 'remover'], [$GESTAO]);

            // Turmas, ofertas (turma + disciplina + professor) e grade horária
            $r->get('/turmas', [TurmaController::class, 'listar']);
            $r->post('/turmas', [TurmaController::class, 'criar'], [$GESTAO]);
            $r->get('/turmas/{id}', [TurmaController::class, 'mostrar']);
            $r->patch('/turmas/{id}', [TurmaController::class, 'atualizar'], [$GESTAO]);
            $r->delete('/turmas/{id}', [TurmaController::class, 'remover'], [$GESTAO]);
            $r->get('/turmas/{id}/alunos', [TurmaController::class, 'alunos'], [$EQUIPE_PROF]);
            $r->get('/turmas/{id}/ofertas', [TurmaController::class, 'ofertas']);
            $r->post('/turmas/{id}/ofertas', [TurmaController::class, 'criarOferta'], [$GESTAO]);
            $r->get('/ofertas', [TurmaController::class, 'listarOfertas']);
            $r->get('/ofertas/{id}', [TurmaController::class, 'mostrarOferta']);
            $r->patch('/ofertas/{id}', [TurmaController::class, 'atualizarOferta'], [$GESTAO]);
            $r->delete('/ofertas/{id}', [TurmaController::class, 'removerOferta'], [$GESTAO]);
            $r->get('/ofertas/{id}/horarios', [TurmaController::class, 'horarios']);
            $r->post('/ofertas/{id}/horarios', [TurmaController::class, 'criarHorario'], [$GESTAO]);
            $r->delete('/horarios/{id}', [TurmaController::class, 'removerHorario'], [$GESTAO]);
            $r->get('/grade', [TurmaController::class, 'grade']);

            // Usuários (funcionários, contas de alunos e responsáveis)
            $r->get('/usuarios', [UsuarioController::class, 'listar'], [$EQUIPE]);
            $r->post('/usuarios', [UsuarioController::class, 'criar'], [$EQUIPE]);
            $r->get('/usuarios/{id}', [UsuarioController::class, 'mostrar'], [$EQUIPE]);
            $r->patch('/usuarios/{id}', [UsuarioController::class, 'atualizar'], [$EQUIPE]);
            $r->post('/usuarios/{id}/desativar', [UsuarioController::class, 'desativar'], [$EQUIPE]);
            $r->post('/usuarios/{id}/reativar', [UsuarioController::class, 'reativar'], [$EQUIPE]);
            $r->post('/usuarios/{id}/reenviar-convite', [UsuarioController::class, 'reenviarConvite'], [$EQUIPE]);
            $r->get('/usuarios/{id}/foto', [UsuarioController::class, 'foto']);

            // Alunos, responsáveis e contatos de emergência
            $r->get('/alunos', [AlunoController::class, 'listar'], [$EQUIPE_PROF]);
            $r->post('/alunos', [AlunoController::class, 'criar'], [$EQUIPE]);
            $r->get('/alunos/{id}', [AlunoController::class, 'mostrar']);
            $r->patch('/alunos/{id}', [AlunoController::class, 'atualizar'], [$EQUIPE]);
            $r->post('/alunos/{id}/acesso', [AlunoController::class, 'criarAcesso'], [$EQUIPE]);
            $r->get('/alunos/{id}/responsaveis', [AlunoController::class, 'responsaveis']);
            $r->post('/alunos/{id}/responsaveis', [AlunoController::class, 'adicionarResponsavel'], [$EQUIPE]);
            $r->delete('/alunos/{id}/responsaveis/{responsavel_id}', [AlunoController::class, 'removerResponsavel'], [$EQUIPE]);
            $r->get('/alunos/{id}/contatos', [AlunoController::class, 'contatos']);
            $r->get('/alunos/{id}/matriculas', [MatriculaController::class, 'doAluno']);

            // Matrículas
            $r->get('/matriculas', [MatriculaController::class, 'listar'], [$EQUIPE]);
            $r->post('/matriculas', [MatriculaController::class, 'criar'], [$EQUIPE]);
            $r->post('/matriculas/{id}/transferir', [MatriculaController::class, 'transferir'], [$EQUIPE]);
            $r->post('/matriculas/{id}/encerrar', [MatriculaController::class, 'encerrar'], [$EQUIPE]);

            // Diário de classe: aulas e chamada
            $r->get('/ofertas/{id}/aulas', [AulaController::class, 'listar'], [$EQUIPE_PROF]);
            $r->post('/ofertas/{id}/aulas', [AulaController::class, 'criar'], [$DOCENTE]);
            $r->get('/aulas/{id}', [AulaController::class, 'mostrar'], [$EQUIPE_PROF]);
            $r->patch('/aulas/{id}', [AulaController::class, 'atualizar'], [$DOCENTE]);
            $r->delete('/aulas/{id}', [AulaController::class, 'remover'], [$DOCENTE]);
            $r->get('/aulas/{id}/chamada', [AulaController::class, 'chamada'], [$EQUIPE_PROF]);
            $r->put('/aulas/{id}/chamada', [AulaController::class, 'registrarChamada'], [$DOCENTE]);

            // Diário de classe: avaliações e notas
            $r->get('/ofertas/{id}/avaliacoes', [AvaliacaoController::class, 'listar']);
            $r->post('/ofertas/{id}/avaliacoes', [AvaliacaoController::class, 'criar'], [$DOCENTE]);
            $r->patch('/avaliacoes/{id}', [AvaliacaoController::class, 'atualizar'], [$DOCENTE]);
            $r->delete('/avaliacoes/{id}', [AvaliacaoController::class, 'remover'], [$DOCENTE]);
            $r->get('/avaliacoes/{id}/notas', [AvaliacaoController::class, 'notas'], [$EQUIPE_PROF]);
            $r->put('/avaliacoes/{id}/notas', [AvaliacaoController::class, 'lancarNotas'], [$DOCENTE]);

            // Pareceres descritivos (por turma e período; por disciplina ou geral)
            $r->get('/turmas/{id}/pareceres', [ParecerController::class, 'listar'], [$EQUIPE_PROF]);
            $r->put('/turmas/{id}/pareceres', [ParecerController::class, 'salvar'], [$DOCENTE]);

            // Boletim, frequência, histórico e mapa da turma
            $r->get('/boletim', [BoletimController::class, 'boletim']);
            $r->get('/frequencia', [BoletimController::class, 'frequencia']);
            $r->get('/historico', [BoletimController::class, 'historico']);
            $r->get('/ofertas/{id}/mapa', [BoletimController::class, 'mapaDaOferta'], [$EQUIPE_PROF]);

            // Painéis e relatórios
            $r->get('/painel', [PainelController::class, 'painel']);
            $r->get('/relatorios/turmas/{id}', [RelatorioController::class, 'turma'], [$EQUIPE_PROF]);
            $r->get('/relatorios/alunos-em-risco', [RelatorioController::class, 'alunosEmRisco'], [$EQUIPE]);

            // Ensino: atividades, entregas e materiais
            $r->get('/atividades', [AtividadeController::class, 'listar']);
            $r->post('/ofertas/{id}/atividades', [AtividadeController::class, 'criar'], [$DOCENTE]);
            $r->get('/atividades/{id}', [AtividadeController::class, 'mostrar']);
            $r->patch('/atividades/{id}', [AtividadeController::class, 'atualizar'], [$DOCENTE]);
            $r->delete('/atividades/{id}', [AtividadeController::class, 'remover'], [$DOCENTE]);
            $r->post('/atividades/{id}/arquivo', [AtividadeController::class, 'enviarArquivo'], [$DOCENTE]);
            $r->get('/atividades/{id}/arquivo', [AtividadeController::class, 'arquivo']);
            $r->get('/atividades/{id}/entregas', [AtividadeController::class, 'entregas'], [$EQUIPE_PROF]);
            $r->post('/atividades/{id}/entrega', [AtividadeController::class, 'entregar'], ['papel:aluno']);
            $r->get('/entregas/{id}/arquivo', [AtividadeController::class, 'arquivoEntrega']);
            $r->put('/entregas/{id}/correcao', [AtividadeController::class, 'corrigir'], [$DOCENTE]);
            $r->get('/ofertas/{id}/materiais', [MaterialController::class, 'listar']);
            $r->post('/ofertas/{id}/materiais', [MaterialController::class, 'criar'], [$DOCENTE]);
            $r->delete('/materiais/{id}', [MaterialController::class, 'remover'], [$DOCENTE]);
            $r->get('/materiais/{id}/arquivo', [MaterialController::class, 'arquivo']);

            // Comunicados e notificações
            $r->get('/comunicados', [ComunicadoController::class, 'listar']);
            $r->post('/comunicados', [ComunicadoController::class, 'criar'], [$EQUIPE_PROF]);
            $r->get('/comunicados/{id}', [ComunicadoController::class, 'mostrar']);
            $r->delete('/comunicados/{id}', [ComunicadoController::class, 'remover'], [$EQUIPE_PROF]);
            $r->get('/notificacoes', [NotificacaoController::class, 'listar']);
            $r->post('/notificacoes/lidas', [NotificacaoController::class, 'marcarTodas']);
            $r->post('/notificacoes/{id}/lida', [NotificacaoController::class, 'marcarLida']);

            // Chat
            $r->get('/chat/contatos', [ChatController::class, 'contatos']);
            $r->get('/conversas', [ChatController::class, 'listar']);
            $r->post('/conversas', [ChatController::class, 'criar']);
            $r->get('/conversas/{id}/mensagens', [ChatController::class, 'mensagens']);
            $r->post('/conversas/{id}/mensagens', [ChatController::class, 'enviar']);
            $r->post('/conversas/{id}/lida', [ChatController::class, 'marcarLida']);

            // Enquetes e pesquisas de satisfação
            $r->get('/enquetes', [EnqueteController::class, 'listar']);
            $r->post('/enquetes', [EnqueteController::class, 'criar'], [$EQUIPE_PROF]);
            $r->get('/enquetes/{id}', [EnqueteController::class, 'mostrar']);
            $r->post('/enquetes/{id}/respostas', [EnqueteController::class, 'responder']);
            $r->get('/enquetes/{id}/resultados', [EnqueteController::class, 'resultados'], [$EQUIPE_PROF]);
            $r->post('/enquetes/{id}/encerrar', [EnqueteController::class, 'encerrar'], [$EQUIPE_PROF]);
            $r->delete('/enquetes/{id}', [EnqueteController::class, 'remover'], [$EQUIPE_PROF]);

            // Calendário escolar e agenda pessoal
            $r->get('/eventos', [EventoController::class, 'listar']);
            $r->post('/eventos', [EventoController::class, 'criar']);
            $r->patch('/eventos/{id}', [EventoController::class, 'atualizar']);
            $r->delete('/eventos/{id}', [EventoController::class, 'remover']);

            // Secretaria: informações/FAQ, solicitações, documentos e suporte
            $r->get('/informacoes', [InformacaoController::class, 'listar']);
            $r->post('/informacoes', [InformacaoController::class, 'criar'], [$EQUIPE]);
            $r->patch('/informacoes/{id}', [InformacaoController::class, 'atualizar'], [$EQUIPE]);
            $r->delete('/informacoes/{id}', [InformacaoController::class, 'remover'], [$EQUIPE]);

            $r->get('/solicitacoes', [SolicitacaoController::class, 'listar']);
            $r->post('/solicitacoes', [SolicitacaoController::class, 'criar']);
            $r->get('/solicitacoes/{id}', [SolicitacaoController::class, 'mostrar']);
            $r->post('/solicitacoes/{id}/atender', [SolicitacaoController::class, 'atender'], [$EQUIPE]);
            $r->post('/solicitacoes/{id}/cancelar', [SolicitacaoController::class, 'cancelar']);
            $r->get('/solicitacoes/{id}/anexo', [SolicitacaoController::class, 'anexo']);

            $r->get('/documentos', [DocumentoController::class, 'listar']);
            $r->post('/documentos', [DocumentoController::class, 'emitir'], [$EQUIPE]);
            $r->get('/documentos/{id}/pdf', [DocumentoController::class, 'pdf']);

        });
    });
};
