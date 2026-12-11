# Claude Code en el backend

Qué viene con el repo, qué instala cada desarrollador y qué es personal. El frontend tiene su
propia versión de esta guía.

## Compartido (en Git, llega con `git pull`)

| Ruta | Qué es |
|---|---|
| `AGENTS.md` (vía `CLAUDE.md`) | reglas generales; se carga en cada sesión |
| bloque `<laravel-boost-guidelines>` de `CLAUDE.md` | lo regenera `php artisan boost:update` según `boost.json`; no editarlo a mano |
| `.mcp.json` | servidor MCP `laravel-boost` (`php artisan boost:mcp`) |
| `docs/contexto/` | detalle por tema; se lee solo al tocar ese tema |
| `.claude/skills/` de Boost | `laravel-best-practices`, `testing-best-practices`, `socialite-development`, `tailwindcss-development`, `deploying-to-cloud`, `infer-conventions` |
| `.claude/skills/sql-optimization` | medir e indexar en MariaDB |
| `.claude/skills/revision-codigo` | lista de trampas para revisar un cambio |
| `.claude/agents/` | agentes de solo lectura (abajo) |

## Agentes

| Agente | Para qué | Modelo | Turnos |
|---|---|---|---|
| `log-analyzer` | errores en `storage/logs/laravel.log` y archivos grandes | haiku | 12 |
| `laravel-reviewer` | revisar un cambio mediano o grande | sonnet | 15 |
| `database-analyst` | consultas lentas, EXPLAIN, índices (solo `SELECT`/`SHOW`/`EXPLAIN`/`ANALYZE SELECT`) | sonnet | 20 |
| `security-auditor` | auth, permisos, IDOR, inyección, gate del frontend vs. API | sonnet | 25 |

Ninguno tiene `Edit`/`Write`. Corren en su propio contexto y devuelven un informe corto
(hallazgos, archivos, impacto, recomendación). Un cambio chico no se delega.

## Lo que cada desarrollador instala

| Herramienta | Obligatoria | Cómo |
|---|---|---|
| Claude Code | sí | <https://docs.claude.com/claude-code> |
| PHP + Composer | sí | el MCP de Boost corre con `php artisan boost:mcp` |
| Python 3 | solo si usas Headroom | en Windows se invoca con `py` (el alias `python3` de la tienda no funciona) |
| Plugin Ponytail | opcional | `/plugin` → marketplace `DietrichGebert/ponytail` → `ponytail` |
| Plugin Headroom | opcional | `/plugin` → "Headroom: Large File and Log Reader" (útil aquí por `laravel.log`) |
| SkillSpector (NVIDIA) | opcional | `uv tool install git+https://github.com/NVIDIA/skillspector.git`; ver abajo |

Las reglas de `AGENTS.md` funcionan sin los plugins; `log-analyzer` usa Headroom si está y si
no, `grep`/`tail`. Ningún archivo compartido los exige.

## SkillSpector: revisar una skill o un plugin antes de instalarlo

[SkillSpector](https://github.com/NVIDIA/skillspector) es el escáner de NVIDIA que busca
riesgos de seguridad en skills de agentes (inyección de prompt, envío de datos afuera,
permisos de más, dependencias sin versión fija, etc.). No es una skill ni un plugin de
Claude: es un programa de terminal. Es **opcional**; úsalo antes de instalar una skill o un
plugin de terceros, o al agregar una skill al repo.

Instalación (una vez por máquina; necesita [`uv`](https://docs.astral.sh/uv/), que baja
el Python que haga falta):

```bash
uv tool install git+https://github.com/NVIDIA/skillspector.git   # deja skillspector en ~/.local/bin
skillspector --version                                           # probado con v2.13.9
uv tool upgrade skillspector                                     # actualizar
```

Uso, siempre con `--no-llm` (solo análisis estático: no pide llaves de API ni manda la skill
a ningún servicio):

```bash
skillspector scan ./ruta/a/la-skill/ --no-llm                 # una skill (carpeta con SKILL.md)
skillspector scan .claude/skills --recursive --no-llm         # todas las del repo
skillspector scan https://github.com/autor/skill --no-llm      # una skill antes de bajarla
skillspector scan ./skill/ --no-llm -f markdown -o informe.md  # informe en archivo (también json, sarif)
```

- Sale con código `1` si encuentra algo, así que sirve en un script. Da un puntaje de 0 a 100,
  una severidad y una recomendación (con HIGH dice `DO NOT INSTALL`).
- El puntaje no es un veredicto: lee los hallazgos. Las skills de Boost (`laravel-best-practices`,
  etc.) las regenera `php artisan boost:update`: si una sale alta, revisa el hallazgo antes de
  tocarla, porque el cambio se pierde al regenerar.
- El análisis con LLM (sin `--no-llm`) es más preciso, pero necesita un proveedor configurado
  (`SKILLSPECTOR_PROVIDER` y su llave; `claude_cli` usa la sesión de Claude Code) y le envía el
  contenido de la skill. No lo uses con skills que tengan datos internos.

## Recomendado: desactivar Vercel en este repo

Si tienes el plugin de Vercel, desactívalo aquí: OMNIA no usa Vercel y el plugin carga unas 45
descripciones de skills y un texto largo en cada sesión. En tu `.claude/settings.local.json`
(personal; no se commitea) agrega:

```json
"enabledPlugins": { "vercel@claude-plugins-official": false }
```

Solo aplica a este repo (sigue activo en tus otros proyectos) y a las sesiones nuevas.

## Personal (nunca en Git)

- `.claude/settings.local.json`: permisos aprobados y plugins activados solo para ti (está en
  `.gitignore`).
- `~/.claude/`: plugins de usuario, memoria automática y ajustes globales.
