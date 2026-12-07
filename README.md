<a name="english"></a>
<h1 align="center">Marcaí</h1>

<p align="center">
<b>Technical case study of a personal project</b><br>
A multi-tenant scheduling and ordering web application, designed and built solo.
</p>

<p align="center"><b>English</b> · <a href="#portugues">Português</a></p>

> The full repository is private. This one documents the architecture, the technical decisions and the testing approach, and includes **[selected source files](code/README.md)** (tenant isolation, the availability engine, the booking lock, the payment gateway and their tests), copied unedited from the private repository.

## Overview

Each tenant gets its own subdomain, branding, services and schedule. The public pages work on a phone with no account and no install (PWA), and the owner runs everything from one panel with real-time alerts.

- **Multi-tenancy.** Subdomain isolation, with the tenant resolved before route model binding, a global scope on every tenant-owned model and per-host sessions.
- **Availability engine.** Several periods per day, services that span more than one slot, per-location and per-professional calendars, group classes with capacity, recurrence and blocked dates. Day grids are cached under versioned keys, and bookings take a lock and re-check inside it, so two requests can never take the same slot.
- **Two modes.** Services with appointments, and products with orders.
- **Real time.** Reminders over WebSockets (Laravel Reverb) and Web Push.
- **External payment gateway.** Idempotent calls, webhooks treated as hints and verified against the API, and a log of every call and decision.
- **Team access.** Owner, staff logins, and professionals who only see their own calendar.
- **AI configuration assistant.** A chat that builds the tenant's configuration from a photo or PDF and imports the schedule. Nothing is saved without the owner's confirmation.
- **Privacy.** Public pages never look customers up by phone, and personal data stays out of logs and error reports.

<p>
<img src="docs/img/public-salon.jpg" width="190" alt="Booking wizard, professional step">
<img src="docs/img/booking-time-slots.jpg" width="190" alt="Booking wizard, time slot step">
</p>
<p>
<img src="docs/img/panel-reports.jpg" width="49%" alt="Reports screen of the owner panel">
<img src="docs/img/panel-ai-assistant.jpg" width="49%" alt="AI configuration assistant">
</p>
<p>
<img src="docs/img/panel-team.jpg" width="49%" alt="Team access screen">
</p>

## By the numbers

| | |
|---|---|
| Commits since the first one (22 Sep 2026) | 350+ |
| Automated tests | 900+, in 103 files, plus Playwright browser tests |
| Database migrations | 86 |
| Models / services / controllers | 44 / 54 / 63 |
| Vue pages / components | 100 / 49 |
| Scheduled commands | 19 |

## Stack

`Laravel 12` `PHP 8.4` `Vue 3` `Inertia.js` `Tailwind CSS 4` `Vite 7` `MySQL 8` `Valkey` `Laravel Reverb` `Docker Compose` `Caddy` `Web Push` `Playwright` `PHPUnit`

## How it is built

- **[Architecture](docs/architecture.md)**: request flow with tenant isolation, the booking lock, the payment gateway flow and the deploy pipeline, as diagrams.
- **[Technical decisions](docs/decisions.md)**: the rules that came from real bugs, and why they exist.
- **[Selected source code](code/README.md)**: real files from the app and its test suite, with a guide to what to look at in each.

## About

I am Antônio Gabriel, a backend developer from Campo Grande, MS. I built Marcaí alone, using Claude Code test-first and under my review, with automated tests behind every change.

[LinkedIn](https://www.linkedin.com/in/antonio-reis-agr) · [E-mail](mailto:gabrielreis130@gmail.com) · [GitHub profile](https://github.com/AGabrielR)

---

<a name="portugues"></a>
<h2>Português</h2>

<p><a href="#english">English</a> · <b>Português</b></p>

**Estudo de caso técnico de um projeto pessoal.** Uma aplicação web multi-tenant de agendamentos e pedidos, pensada e construída por uma pessoa só.

> O repositório completo é privado. Este documenta a arquitetura, as decisões técnicas e a abordagem de testes, e traz **[arquivos selecionados do código](code/README.md)** (isolamento por tenant, motor de disponibilidade, trava do agendamento, gateway de pagamento e os testes deles), copiados sem edição do repositório privado.

### Visão geral

Cada tenant ganha o próprio subdomínio, com marca, serviços e agenda. As páginas públicas funcionam no celular, sem conta e sem instalação (PWA), e o dono cuida de tudo num painel só, com avisos em tempo real.

- **Multi-tenancy.** Isolamento por subdomínio, com o tenant resolvido antes do route model binding, um escopo global em todo model de tenant e sessão por host.
- **Motor de disponibilidade.** Vários períodos por dia, serviços de mais de um bloco, agenda por unidade e por profissional, turmas com vagas, recorrência e bloqueios. A grade do dia fica em cache com chave versionada, e o agendamento pega uma trava e reconfere dentro dela, então duas requisições nunca pegam o mesmo horário.
- **Dois modos.** Serviços com agendamento e produtos com pedido.
- **Tempo real.** Lembretes por WebSocket (Laravel Reverb) e Web Push.
- **Gateway de pagamento externo.** Chamadas idempotentes, webhook tratado como dica e conferido na API, e registro de cada chamada e decisão.
- **Acesso da equipe.** Dono, logins de funcionário e profissionais que só veem a própria agenda.
- **Assistente de configuração com IA.** Um chat que monta a configuração do tenant a partir de uma foto ou PDF e importa a agenda. Nada é salvo sem a confirmação do dono.
- **Privacidade.** As páginas públicas nunca buscam cliente pelo telefone, e dado pessoal fica fora de log e de registro de erro.

### Em números

| | |
|---|---|
| Commits desde o primeiro (22/09/2026) | mais de 350 |
| Testes automatizados | mais de 900, em 103 arquivos, mais testes de navegador com Playwright |
| Migrations | 86 |
| Models / services / controllers | 44 / 54 / 63 |
| Páginas Vue / componentes | 100 / 49 |
| Comandos agendados | 19 |

### Como foi construído

- **[Arquitetura](docs/pt-BR/arquitetura.md)**: fluxo da requisição com isolamento por tenant, a trava do agendamento, o fluxo do gateway de pagamento e o deploy, em diagramas.
- **[Decisões técnicas](docs/pt-BR/decisoes.md)**: as regras que nasceram de defeitos reais e o motivo de cada uma.
- **[Código selecionado](code/README.md)**: arquivos reais do app e da suíte de testes, com um guia do que olhar em cada um.

### Sobre

Sou o Antônio Gabriel, desenvolvedor backend de Campo Grande, MS. Construí o Marcaí sozinho, usando o Claude Code com testes primeiro e sob a minha revisão, com testes automatizados em cada mudança.

[LinkedIn](https://www.linkedin.com/in/antonio-reis-agr) · [E-mail](mailto:gabrielreis130@gmail.com) · [Perfil no GitHub](https://github.com/AGabrielR)

<sub>© 2026 Antônio Gabriel. Todos os direitos reservados. O código aqui é publicado só para leitura, sem licença de reuso.</sub>
