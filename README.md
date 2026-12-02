<a name="english"></a>
<h1 align="center">Marcaí</h1>

<p align="center">
<b>Scheduling and ordering platform for small businesses</b><br>
Designed, built and operated solo, live in production since September 2026.
</p>

<p align="center">
<a href="https://marcaionline.com.br"><img src="https://img.shields.io/badge/Live-marcaionline.com.br-0D9488?style=for-the-badge" alt="Live site"></a>
<a href="https://agabrielr.github.io/"><img src="https://img.shields.io/badge/Portfolio-ver_online-111111?style=for-the-badge" alt="Portfolio"></a>
</p>

<p align="center"><b>English</b> · <a href="#portugues">Português</a></p>

> The source code is private. This repository is a case study: what the product does, how it is built and why, with screenshots of the real system.

## Try it

These two businesses are sample accounts running inside the live system. No sign-up needed.

- **[Book at Salão Aurora](https://salao-aurora.marcaionline.com.br/)**: a salon with professionals, services and a booking wizard.
- **[Order at Forno & Afeto](https://forno-e-afeto.marcaionline.com.br/)**: a bakery in the products mode, with a cart and a pickup or delivery window.
- **[The landing page](https://marcaionline.com.br)**

<p>
<img src="docs/img/public-salon.jpg" width="190" alt="Booking page of a sample salon">
<img src="docs/img/public-bakery.jpg" width="190" alt="Order page of a sample bakery">
<img src="docs/img/booking-time-slots.jpg" width="190" alt="Time slot step of the booking wizard">
<img src="docs/img/landing.jpg" width="190" alt="Landing page">
</p>

## What it does

Each business gets its own subdomain, brand, services and schedule. Customers book or order from their phone with no account and no app install (it is a PWA). The owner runs everything from one panel, with real-time alerts, WhatsApp messages ready to send and the numbers of the month.

- **Two modes.** Services with appointments, and products with orders.
- **Availability engine.** Several periods per day, services that span more than one slot, per-location and per-professional calendars, group classes with capacity, recurrence and blocked dates.
- **Pix payments.** Quotes with deposits, Pix required to hold a slot, and monthly subscriptions. The money goes straight to the business's own Mercado Pago account and never passes through the platform.
- **Real time.** Reminders before each appointment over WebSockets (Laravel Reverb) and Web Push on the phone.
- **Team access.** Owner, staff logins and professionals who only see their own calendar.
- **Customers and loyalty.** Customer records per business, family members on one phone number, "the usual" order in one tap, subscriptions and promotions.
- **Reports and reviews.** Revenue, ticket, cancellations, by service and by professional, plus customer ratings.
- **AI setup assistant.** A chat that builds the business configuration from a photo or PDF of a price list and imports the schedule. Nothing is saved without the owner's confirmation.
- **Privacy.** Public pages never look customers up by phone, personal data stays out of logs and error reports, and there are legal pages and a hard-delete flow.

<p>
<img src="docs/img/panel-reports.jpg" width="49%" alt="Reports screen of the owner panel">
<img src="docs/img/panel-ai-assistant.jpg" width="49%" alt="AI setup assistant">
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

`Laravel 12` `PHP 8.4` `Vue 3` `Inertia.js` `Tailwind CSS 4` `Vite 7` `MySQL 8` `Valkey` `Laravel Reverb` `Docker Compose` `Caddy` `Mercado Pago` `Web Push` `Playwright` `PHPUnit`

## How it is built

- **[Architecture](docs/architecture.md)**: request flow with tenant isolation, the booking lock, the Pix flow and the deploy pipeline, as diagrams.
- **[Technical decisions](docs/decisions.md)**: the rules that came from real bugs, and why they exist.

## About

I am Antônio Gabriel, a backend developer from Campo Grande, MS. I built Marcaí alone, using Claude Code under my direction and review, with automated tests behind every change.

[Portfolio](https://agabrielr.github.io/) · [LinkedIn](https://www.linkedin.com/in/antonio-reis-agr/) · [E-mail](mailto:gabrielreis130@gmail.com) · [GitHub profile](https://github.com/AGabrielR)

---

<a name="portugues"></a>
<h2>Português</h2>

<p><a href="#english">English</a> · <b>Português</b></p>

**Plataforma de agendamentos e pedidos para pequenos negócios.** Pensada, construída e operada por uma pessoa só, no ar desde setembro de 2026.

> O código-fonte é privado. Este repositório é um estudo de caso: o que o produto faz, como foi construído e por quê, com prints do sistema de verdade.

### Teste agora

Os dois negócios abaixo são contas de exemplo dentro do sistema no ar. Não precisa cadastro.

- **[Agendar no Salão Aurora](https://salao-aurora.marcaionline.com.br/)**: um salão com profissionais, serviços e assistente de agendamento.
- **[Fazer um pedido na Forno & Afeto](https://forno-e-afeto.marcaionline.com.br/)**: uma confeitaria no modo produtos, com carrinho e janela de retirada ou entrega.
- **[A landing page](https://marcaionline.com.br)**

### O que faz

Cada negócio ganha o próprio endereço, com a sua marca, seus serviços e a sua agenda. O cliente agenda ou pede pelo celular, sem criar conta e sem baixar aplicativo (é um PWA). O dono cuida de tudo num painel só, com aviso em tempo real, mensagem pronta de WhatsApp e os números do mês.

- **Dois modos.** Serviços com agendamento e produtos com pedido.
- **Motor de disponibilidade.** Vários períodos por dia, serviços de mais de um bloco, agenda por unidade e por profissional, turmas com vagas, recorrência e bloqueios.
- **Pagamento por Pix.** Orçamento com sinal, Pix obrigatório para segurar o horário e mensalidades. O dinheiro vai direto para a conta do Mercado Pago do próprio negócio e nunca passa pela plataforma.
- **Tempo real.** Lembrete antes de cada atendimento por WebSocket (Laravel Reverb) e notificação no celular (Web Push).
- **Acesso da equipe.** Dono, logins de funcionário e profissionais que só veem a própria agenda.
- **Clientes e fidelidade.** Cadastro por negócio, família no mesmo telefone, "o de sempre" em um toque, assinaturas e promoções.
- **Relatórios e avaliações.** Faturamento, ticket, cancelamentos, por serviço e por profissional, e a nota dos clientes.
- **Assistente de configuração com IA.** Um chat que monta a configuração do negócio a partir da foto ou do PDF da tabela de preços e importa a agenda. Nada é salvo sem a confirmação do dono.
- **Privacidade.** A página pública nunca busca cliente pelo telefone, dado pessoal fica fora de log e de registro de erro, e há páginas legais e exclusão definitiva.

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

- **[Arquitetura](docs/pt-BR/arquitetura.md)**: fluxo da requisição com isolamento por negócio, a trava do agendamento, o fluxo do Pix e o deploy, em diagramas.
- **[Decisões técnicas](docs/pt-BR/decisoes.md)**: as regras que nasceram de defeitos reais e o motivo de cada uma.

### Sobre

Sou o Antônio Gabriel, desenvolvedor backend de Campo Grande, MS. Construí o Marcaí sozinho, usando o Claude Code sob a minha direção e revisão, com testes automatizados em cada mudança.

[Portfólio](https://agabrielr.github.io/) · [LinkedIn](https://www.linkedin.com/in/antonio-reis-agr/) · [E-mail](mailto:gabrielreis130@gmail.com) · [Perfil no GitHub](https://github.com/AGabrielR)

<sub>© 2026 Antônio Gabriel. Todos os direitos reservados. Este repositório contém só documentação e imagens.</sub>
