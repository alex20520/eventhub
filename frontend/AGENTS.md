# Frontend

- Стили компонентов задавай Tailwind utility-классами, без CSS-модулей. Общие наборы классов переиспользуй через `cva` или `cn`; глобальный CSS оставляй для токенов, темы и базовых правил.
- Вместо относительных импортов используй алиасы: `#/` → `src/`, `@/` → `app/`, `~/` → корень фронтенда. Общие пакеты импортируй через `@repo/core/...` и `@repo/api/...`.
- Route groups используй для общих layouts, границ загрузки/ошибок и логических разделов; см. [правила и рабочую схему](docs/architecture.md#группировка-страниц). Пустые группы заранее не создавай.

## Компоненты, формы и данные

- Сложные условия выноси из JSX в именованные константы.
- Объёмные обработчики выноси из разметки.
- Используй возможности React Hook Form.
- Разделяй большие компоненты по ответственности.
- Логику сценария отделяй от отображения.
- Повторяющуюся чистую логику выноси в функции.
- Переиспользуй общую логику похожих форм.
- Схемы валидации выноси из компонентов.

<!-- BEGIN:nextjs-agent-rules -->

## This is NOT the Next.js you know

This version has breaking changes — APIs, conventions, and file structure may all differ from your training data. Read the relevant guide in `node_modules/next/dist/docs/` (resolved from this file's directory; in monorepos the `next` package may not be visible from the repo root) before writing any code. Heed deprecation notices.

This block is written and re-added by `next dev` — verify at `node_modules/next/dist/server/lib/generate-agent-files.js`. Removing it from a diff only re-creates the uncommitted change; committing it with your work keeps the tree clean.

<!-- END:nextjs-agent-rules -->
