# Decisões técnicas

[English](../decisions.md) · [Voltar ao estudo de caso](../../README.md)

Quase todas essas regras existem porque algo deu errado uma vez. Cada item diz qual é a regra e o motivo, e quando ela veio de um incidente real eu digo.

## Multi-tenancy

**1. O negócio é resolvido antes de qualquer outra coisa.** O middleware do negócio entra no começo do grupo web, nunca no fim. O route model binding faz parte desse grupo, então, se o negócio fosse resolvido depois dele, o binding rodaria sem o escopo e um cliente abriria o registro de outro negócio pela URL. Isso já aconteceu. Um teste trava o caso: o dono não consegue editar um serviço que é de outro negócio.

**2. O negócio nunca vem da requisição.** Ele vem do host, fica num objeto de contexto, e todo model de negócio aplica um escopo global sozinho. O código do painel não repete `where tenant_id`, porque o filtro repetido esconde erro de escopo em vez de evitar.

**3. O cookie é por host.** O domínio da sessão fica vazio, então o painel de cada negócio tem a própria sessão. Com um domínio pai compartilhado, o cookie do administrador era enviado para todo subdomínio de cliente a cada requisição.

## Agenda

**4. Agendar é serializado e reconferido.** Criar um agendamento pega uma trava por negócio e dia e confirma a vaga de novo dentro da trava. Todos os caminhos de criação passam pelos mesmos serviços. É isso que impede dois clientes de pegarem o mesmo horário.

**5. O cache tem um contrato.** A grade de um dia fica em cache numa chave com versão. Tudo que muda horário, serviço ou configuração precisa subir a versão, e tudo que muda um agendamento precisa esquecer aquele dia. A regra está escrita porque uma invalidação esquecida faz a página pública oferecer um horário que já foi, por até cinco minutos.

**6. Serviço de vários blocos fica num período só.** Um serviço de 60 minutos feito de dois blocos só é oferecido se os dois caírem no mesmo período de funcionamento. Senão, um combo atravessaria o intervalo de almoço.

**7. Cada unidade tem a própria agenda.** A grade de disponibilidade devolve dois mapas de ocupação, um geral e um por unidade. Juntar os dois num só ou fazia as unidades se bloquearem, ou fazia um negócio sem unidades parar de ver conflito.

## Tempo

**8. Um fuso para guardar, o de quem vê para mostrar.** O servidor trocava de fuso por negócio, e os registros gravados por partes diferentes do sistema ficavam fora de ordem. Agora tudo é gravado no fuso da aplicação. O "hoje" de um negócio é sempre calculado de forma explícita no fuso dele, e a data mostrada a uma pessoa é convertida para o fuso de quem está olhando.

**9. Intervalo contra coluna datetime se converte para o fuso do app, não para UTC.** Com UTC, a janela do dia andava três horas, e uma mensalidade paga logo depois da meia-noite caía no dia errado do relatório de faturamento. Quem pegou foi o build noturno, que roda justo na meia-noite do fuso da capital. Hoje um teste cobre esse caso exato.

## Pagamentos

**10. A plataforma nunca segura o dinheiro.** Cada negócio conecta a própria conta do Mercado Pago. O token fica criptografado, fora do preenchimento em massa e da serialização, e mascarado na auditoria. O cliente paga o preço normal, e a taxa do gateway sai da conta do próprio negócio, o que a tela mostra.

**11. O aviso do gateway é uma dica, não um fato.** A notificação só dispara uma consulta. O status do pagamento é sempre buscado no gateway com o token do próprio negócio, e um comando por minuto confere os Pix em aberto para o caso de a notificação nunca chegar.

**12. Chamadas idempotentes e limpeza no gateway também.** As orders são criadas com chave de idempotência. Quando um horário segurado é liberado ou um agendamento é cancelado, a order é cancelada no gateway também, para ninguém pagar por algo que não existe mais.

**13. Sem devolução automática.** Se um pagamento chega para um agendamento que já foi cancelado, ele fica registrado e o dono é avisado para devolver pelo gateway.

**14. Toda integração registra cada chamada, aviso e decisão.** Método, caminho, status, tempo e ids, num canal próprio guardado por 90 dias. Nunca o token, nunca o código Pix, nunca dado pessoal. A falta de um log já custou uma rodada inteira de tentativa e erro com uma referência de pagamento que só aceitava letras, números e traço.

## Segurança e privacidade

**15. O limite de tentativas de login é por login e IP.** Cinco senhas erradas bloqueiam esse par, mesmo que a senha certa venha depois, e o bloqueio dobra até uma hora. É por par de propósito: quem tenta a senha de um dono de outro lugar não tranca o dono do lado de fora.

**16. Os limites de uso têm nome e valem por negócio.** A operadora de celular põe muita gente atrás do mesmo IP, então um limite numérico compartilhado fazia clientes sem relação se bloquearem. Um teste falha se alguma rota voltar a um limite numérico sem nome. Os formulários de agendamento também têm um campo escondido de armadilha para robô.

**17. Logo sem upload de SVG.** O logo é servido do mesmo domínio do painel, então um SVG com script seria XSS entre visitante e dono.

**18. Canal em tempo real confere duas coisas.** Um canal privado só é autorizado se o negócio da requisição for o do canal e o usuário pertencer a esse negócio. Conferir só o usuário deixaria alguém escutar o canal de outro negócio trocando o host.

**19. Presença sem vazar nomes.** A tela "quem está online", do administrador, não usa canal de presença, porque todo membro de um recebe a lista dos outros. Ela usa um canal privado que leva só contagens, e os nomes vêm por HTTP comum, com login.

**20. Dado pessoal fica fora de log.** O login é mascarado no registro de acessos, o registro de erros e a auditoria não levam dado pessoal, o funil da landing guarda só totais, e os registros de acesso ficam por seis meses e depois são apagados. A página pública nunca busca cliente pelo telefone.

## Entrega

**21. A suíte sozinha não basta, então há um teste de fumaça no navegador.** Três defeitos foram para a produção com a suíte do PHPUnit verde: um menu apagado do layout do painel, uma tela que ficou preta por um `null` numa prop e um 419 no login causado por cookie duplicado. Nos três a rota respondia 200. Hoje um teste de fumaça com Playwright abre as páginas de verdade.

**22. A imagem de produção não monta o código.** O PHP nunca relê o disco, então todo deploy é um build seguido de reinício, nunca um `git pull` solto.

**23. Volume nomeado pode congelar o frontend em silêncio.** O Docker só copia os arquivos públicos da imagem para o volume quando ele está vazio, então, depois do primeiro deploy, os assets novos nunca chegavam ao nginx e nada falhava. Agora a imagem guarda os assets numa pasta à parte, o entrypoint sincroniza na subida, e o deploy compara o manifest servido com o da imagem antes de dar a versão por boa.

**24. Montagem de arquivo único segue o arquivo antigo.** Quando o git trocava um arquivo de configuração, o container continuava lendo a versão anterior. O deploy agora compara o arquivo do disco com o de dentro do container e recria o container quando diferem.

**25. A versão do PHP é fixa.** O deploy não baixa imagens novas, então uma tag solta deixou o servidor numa versão sem uma correção de segurança. A versão exata está nos dois Dockerfiles, e correção de segurança significa trocar esse número e publicar.

**26. O deploy roda numa janela noturna.** Um commit no main entra no ar entre 23h e 23h59 (horário do Amazonas), para os containers não reiniciarem enquanto os clientes agendam. Fora da janela há um botão "publicar agora" para correção urgente. Commit que falhou não é retentado até vir um novo, para não entrar num laço de rebuild.

**27. O aviso de deploy não depende do app.** Ele sai de um script no servidor, com as credenciais num arquivo que só existe lá. Se o app falhar ao subir, o alerta sai do mesmo jeito.

## Como eu trabalho

Construo com o Claude Code sob a minha direção e revisão, e as regras acima estão escritas no repositório, para que toda mudança, minha ou do assistente, comece das mesmas restrições. Tudo que mexe em escopo de negócio, disponibilidade ou autenticação precisa de teste, e as telas precisam caber num celular de 320 px antes de ir ao ar.
