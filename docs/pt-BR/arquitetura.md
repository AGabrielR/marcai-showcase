# Arquitetura

[English](../architecture.md) · [Voltar ao estudo de caso](../../README.md)

O Marcaí é um monólito em Laravel 12 com frontend em Vue 3 e Inertia. Uma aplicação só atende todos os negócios, e cada negócio chega a ela pelo próprio subdomínio. Os diagramas abaixo mostram os quatro fluxos que sustentam a maior parte do desenho.

## Containers

```mermaid
flowchart LR
    U["Navegador ou celular"] --> C["Caddy<br/>HTTPS por subdomínio"]
    C --> N["nginx"]
    N --> A["app<br/>PHP-FPM, Laravel"]
    A --> M[("MySQL 8")]
    A --> V[("Valkey<br/>cache, sessão, fila")]
    Q["worker da fila"] --> V
    S["agendador<br/>roda a cada minuto"] --> A
    R["Reverb<br/>servidor WebSocket"]
    A --> R
    U -. "WebSocket" .-> R
    A --> G["Mercado Pago"]
    A --> T["Telegram e Web Push"]
```

Tudo roda em Docker Compose, no desenvolvimento e na produção. A imagem de produção não monta o código: os assets e o `vendor` entram no build.

## 1. Uma requisição e o isolamento por negócio

```mermaid
sequenceDiagram
    participant B as Navegador
    participant C as Caddy
    participant L as Laravel
    participant D as MySQL
    B->>C: https://negocio.exemplo/painel/servicos/12
    C->>L: GET /tls-check?domain=negocio.exemplo
    L-->>C: 200 só para negócio cadastrado e ativo
    C->>L: repassa a requisição
    Note over L: O ResolveTenant roda primeiro<br/>define o negócio atual pelo host
    Note over L: O route model binding roda depois<br/>então o escopo do negócio já vale
    L->>D: select em services onde id = 12 e tenant_id = atual
    D-->>L: registro ou nada
    L-->>B: página Inertia, ou 404 para registro de outro negócio
```

- O negócio vem do host e fica num `TenantContext`. Nunca é lido do corpo da requisição.
- Todo model que pertence a um negócio usa um trait que adiciona um escopo global e preenche o `tenant_id` na criação. O código do painel nunca escreve `where tenant_id`.
- O `ResolveTenant` entra no começo do grupo web. Se rodasse depois do route model binding, um cliente abriria o registro de outro negócio adivinhando o id.
- O Caddy emite o certificado sob demanda, mas antes pergunta ao app se o domínio é de um negócio ativo. Sem essa conferência, qualquer pessoa apontando um domínio para o servidor gastaria a cota de certificados.

## 2. Agendar um horário

```mermaid
sequenceDiagram
    participant P as Página pública
    participant A as AppointmentService
    participant K as Trava de cache
    participant G as Grade de disponibilidade
    P->>A: book(serviço, dia, horário)
    A->>K: pega a trava "negócio 7, agendamento, 2026-12-05"
    A->>G: confere os horários de novo, dentro da trava
    alt horário ainda livre
        A->>A: cria o agendamento
        A->>G: esquece a grade em cache daquele dia
        A-->>P: confirmado
    else horário ocupado nesse meio tempo
        A-->>P: indisponível, escolha outro
    end
    A->>K: solta a trava
```

- A grade de um dia fica em cache numa chave com versão: `tenant:{id}:v{versão}:day:{data}`.
- Mudar horário de funcionamento, serviço ou configuração sobe a versão do negócio e derruba todo o cache dele. Mudar um agendamento derruba só aquele dia.
- Um agendamento só nasce pelos serviços de agendamento, de pedido ou de recorrência, e todos pegam a trava e reconferem a vaga. Nada cria agendamento direto.
- Um serviço feito de vários blocos só é oferecido se todos couberem no mesmo período, então um combo nunca atravessa o intervalo de almoço.

## 3. Pagar com Pix

```mermaid
sequenceDiagram
    participant Cl as Cliente
    participant M as Marcaí
    participant MP as Mercado Pago
    Cl->>M: agenda, e o negócio exige pagamento
    M->>M: agendamento nasce Pendente com prazo de pagamento
    M->>MP: cria a order, com chave de idempotência
    MP-->>M: código Pix e QR
    M-->>Cl: mostra o Pix e consulta a cada 5 segundos
    MP-->>M: aviso, só como gatilho
    M->>MP: consulta a order com o token do próprio negócio
    MP-->>M: pago
    M->>M: trava a linha do pagamento, aplica e marca Confirmado
    Note over M: Prazo vencido sem pagamento:<br/>confere uma última vez, cancela a order no gateway,<br/>libera o horário
```

- O negócio conecta a própria conta do Mercado Pago. O token fica criptografado, fora da serialização e mascarado na auditoria. A plataforma nunca segura o dinheiro.
- O aviso do gateway é só um gatilho. O pagamento é sempre consultado no gateway antes de ser aceito, e um comando por minuto cobre o caso de o aviso nunca chegar.
- Quando um horário segurado é liberado, a order também é cancelada no gateway, para ninguém pagar por um horário que não existe mais.
- Pagamento que chega para agendamento já cancelado fica registrado, e o dono é avisado para devolver pelo gateway. A plataforma nunca devolve dinheiro sozinha.
- Cada chamada, cada aviso e cada decisão vai para um canal de log próprio, nunca com o token nem o código Pix.

## 4. Do commit à produção

```mermaid
flowchart TD
    A["Commit no main"] --> B["Timer confere a cada 2 minutos"]
    B --> C{"Dentro da janela noturna?"}
    C -- "não" --> D["Espera, ou alguém aperta Publicar agora"]
    D --> E
    C -- "sim" --> E["Build das imagens"]
    E --> F{"Build ok?"}
    F -- "não" --> G["Nada sobe, aviso no Telegram, sem laço de retentativa"]
    F -- "sim" --> H["Sobe os containers novos"]
    H --> I["Roda as migrations"]
    I --> J["Health check no nginx"]
    J --> K["Compara o manifest de assets servido com o da imagem"]
    K --> L["Relatório no Telegram: o que subiu e quais migrations rodaram"]
```

- O deploy acontece numa janela noturna fixa, para os containers não reiniciarem enquanto os clientes agendam.
- Build quebrado nunca sobe: o build roda antes de trocar os containers.
- O health check vai para o nginx, não para o Caddy, que travaria esperando um certificado que ainda não existe.
- As migrations ficam compatíveis com a versão anterior do código. Uma versão acrescenta colunas e tabelas, e nunca renomeia nem apaga no mesmo deploy.
- O aviso de deploy sai de um script no servidor, fora da aplicação, então uma falha ao subir o app não silencia o alerta.

## Frontend

- Vue 3 com Composition API, Inertia para as rotas e Tailwind CSS 4.
- Cada tela carrega sob demanda. A divisão reduziu a página pública de agendamento de cerca de 1,2 MB de JavaScript para cerca de 350 KB.
- As cores da marca vêm do negócio, e toda tela precisa caber num celular de 320 px de largura sem rolar para o lado.
