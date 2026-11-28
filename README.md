<h1 align="center">Liga WML: CM 01/02 online e automatizado</h1>

<p align="center">
  Tudo o que roda a <b>World Manager League</b>: uma liga online de Championship Manager 01/02 (GS Mod v8),
  com jogos em rede, site, súmulas, estatísticas, prints e transmissão ao vivo, sem precisar de um jogador para hospedar.
</p>

## O que é

Na liga, cada rodada tem dezenas de jogos de CM 01/02 em rede entre técnicos de vários lugares. Fazer isso na mão
(alguém hospedar, os dois combinarem, tirar print de tudo, digitar o resultado, controlar cartões e suspensões) dava
muito trabalho e muita confusão. Este projeto automatiza o caminho inteiro:

1. **O site da liga** (PHP + MySQL): os técnicos marcam o horário do jogo, e a classificação, as súmulas,
   os suspensos, os rankings e a equipe da rodada saem sozinhos.
2. **O mediador** (na VPS): na hora do jogo, abre o CM como host automático, prepara o save no dia da partida,
   coloca as táticas cadastradas dos dois times e barra os suspensos. Ele espera os dois técnicos entrarem
   pelo Radmin VPN (ou pelo navegador).
3. **Durante a partida** o host:
   - pausa sozinho quando alguém cai e espera ele voltar;
   - manda o jogo ao vivo para o site;
   - salva as táticas que cada time usou, para conferência (VAR).
4. **No fim**:
   - o resultado, os eventos e as estatísticas completas (por jogador e por time) vão para o site;
   - o jogo é aberto de novo, sem rede, para tirar os prints de verdade (panorama, estatísticas, zonas, relatório,
     dados dos times, classificações e táticas), que ficam na página do jogo.

Também dá para jogar **no navegador**, inclusive no celular: o CM roda em WebAssembly e entra no mesmo jogo de rede.

## O que tem aqui

| Pasta | O que é |
|---|---|
| `tools/web/liga/` | O site da liga (PHP 8, MySQL ou SQLite). Competições em pontos corridos, grupos e copa (ida e volta), marcação de horário, sala do jogo, WO, súmula, estatísticas, VAR, prints, suspensões por cartão, rankings, ao vivo, Host Manual (jogo avulso aberto pelo admin) e painel de administração. |
| `tools/web/mediador/` | O mediador (Node.js): conversa com o site e abre, acompanha e fecha os jogos. Tem até 3 jogos ao mesmo tempo e um roteador que leva cada técnico ao jogo certo pelo IP do Radmin. |
| `src/recomp_rt/win/liga_host.c` | O host automático: o código que entra no CM e faz o papel do anfitrião da liga (esperar os técnicos, aplicar suspensões, pausar quedas, resultado, estatísticas, prints). |
| `src/recomp_rt/pure/` | O **CM Ferramentas**: o CM com o otimizador de tática e o assistente de escalação. Funciona até em rede, mesmo com um host comum. |
| `src/recomp_rt/web/`, `tools/web/site/` | O CM no navegador e a página dele, com o modo celular (tela cheia, toque e teclado). |
| `tools/web/relay/` | O relay que liga os navegadores ao jogo de rede. |
| `tools/web/vps/` | A atualização automática da VPS: o PC manda as atualizações pelo Syncthing e a VPS aplica sozinha. |
| `src/`, `include/`, `CMakeLists.txt` | O CM 01/02 recompilado em C (a base técnica de tudo acima). |

## Como funciona, em uma figura

```
 Técnicos (CM do PC via Radmin, ou navegador)
            │
            ▼
   VPS ── mediador (Node) ──► CM host automático (um por jogo)
    │        ▲   │                    │
    │        │   └── prints, estatísticas, táticas, ao vivo
    ▼        │
   Site da liga (PHP + MySQL) ◄── marcação, resultados, painel
```

## O que NÃO está aqui

- **Os arquivos do jogo**: o executável original, o GS Mod v8 e os saves da liga. O CM 01/02 é gratuito para baixar,
  mas os arquivos são dos donos originais e não são distribuídos aqui.
- **Senhas e chaves**: `config.php` do site, `mediador.json` e as chaves do Syncthing ficam só no servidor.
  Use os modelos `config.sample.php` e `mediador.sample.json`.
- **Os dados da liga**: banco de dados, prints e táticas dos times.

## Para montar a sua

Os guias estão em português, em `tools/web/dist/`:

- `LEIAME.md`: o CM no navegador e o servidor web.
- `LEIAME-LIGA.md`: o site da liga (XAMPP, configuração, primeiro acesso).
- `LEIAME-MEDIADOR.md`: o mediador e o host automático.
- `tools/web/vps/LEIA-ME.txt`: a atualização automática da VPS.

Você precisa de: uma VPS Windows com XAMPP e Node.js, o CM 01/02 com o GS Mod v8 instalado nela, o Radmin VPN para os
técnicos que jogam pelo CM do PC, e um domínio com HTTPS para o CM no navegador.

## Créditos e licença

O CM 01/02 recompilado vem do projeto
[CM 01/02: Bosman Edition](https://github.com/maxevans60/cm0102-bosman-edition), de Max Evans, que traduziu o
jogo de 2002 para C, função por função. Toda a parte da liga (host automático, mediador, site, navegador,
ferramentas e scripts) foi feita para a World Manager League.

Licença **GPL-3.0**, a mesma do projeto original (veja `LICENSE`). Championship Manager é marca dos seus donos;
este projeto não tem ligação com eles.
