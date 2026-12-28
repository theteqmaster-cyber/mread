<?php
require_once('/var/www/html/ci_guard.php');
require_once __DIR__ . '/db.php';

header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=no">
    <title>Cannai • mRead — Calm Study Studio</title>
    <style>
        :root {
            --bg-canvas: #13151b;
            --bg-sidebar: #0e1015;
            --bg-surface: #1a1d26;
            --bg-surface-hover: #222633;
            --bg-input: #1b1f29;
            --border: rgba(255, 255, 255, 0.075);
            --border-strong: rgba(255, 255, 255, 0.14);
            --text: #e8ecf2;
            --text-strong: #f8fafc;
            --text-muted: #98a2b3;
            --text-dim: #667085;
            --accent: #10b981;
            --accent-soft: rgba(16, 185, 129, 0.14);
            --accent-text: #6ee7b7;
            --amber: #f59e0b;
            --amber-soft: rgba(245, 158, 11, 0.14);
            --rose: #f43f5e;
            --radius: 14px;
            --mono: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body {
            height: 100%;
            background: var(--bg-canvas);
            color: var(--text);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            -webkit-font-smoothing: antialiased;
            overflow: hidden;
        }

        /* ── SHELL: SPACIOUS FOCUS LAYOUT (RIGHT DRAWER CLOSED BY DEFAULT) ── */
        .studio-shell {
            display: grid;
            grid-template-columns: 256px 1fr;
            height: 100vh;
            width: 100vw;
            position: relative;
            transition: grid-template-columns 0.2s ease;
        }
        .studio-shell.left-collapsed {
            grid-template-columns: 0px 1fr;
        }

        /* ── LEFT SIDEBAR (QUIET, UNCLUTTERED SESSIONS) ── */
        .left-rail {
            background: var(--bg-sidebar);
            border-right: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            min-width: 0;
            height: 100vh;
            overflow: hidden;
            z-index: 30;
        }
        .studio-shell.left-collapsed .left-rail {
            border-right: none;
        }
        .rail-top {
            height: 54px;
            padding: 0 12px 0 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            flex-shrink: 0;
        }
        .brand-link {
            display: flex;
            align-items: center;
            gap: 9px;
            text-decoration: none;
            color: var(--text-strong);
            min-width: 0;
        }
        .brand-mark {
            width: 26px;
            height: 26px;
            border-radius: 8px;
            background: var(--accent-soft);
            color: var(--accent-text);
            display: flex;
            align-items: center;
            justify-content: center;
            font-size: 0.92rem;
            flex-shrink: 0;
        }
        .brand-name {
            font-size: 0.92rem;
            font-weight: 700;
            letter-spacing: -0.02em;
            white-space: nowrap;
        }
        .brand-name small {
            font-weight: 600;
            color: var(--text-dim);
            font-size: 0.75rem;
            margin-left: 4px;
        }
        .rail-controls {
            padding: 4px 12px 10px;
            display: flex;
            flex-direction: column;
            gap: 8px;
            flex-shrink: 0;
        }
        .btn-new-chat {
            width: 100%;
            height: 36px;
            padding: 0 12px;
            border-radius: 10px;
            border: 1px solid var(--border-strong);
            background: var(--bg-surface);
            color: var(--text-strong);
            font-size: 0.82rem;
            font-weight: 600;
            cursor: pointer;
            display: flex;
            align-items: center;
            gap: 8px;
            transition: background 0.15s ease, border-color 0.15s ease;
        }
        .btn-new-chat:hover {
            background: var(--bg-surface-hover);
            border-color: rgba(255, 255, 255, 0.22);
        }
        .btn-new-chat .plus-ico {
            color: var(--accent-text);
            font-size: 1rem;
            font-weight: 700;
        }
        .quiet-input {
            width: 100%;
            height: 33px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 0 10px;
            color: var(--text);
            font-size: 0.78rem;
            outline: none;
            transition: border-color 0.15s ease, background 0.15s ease;
        }
        .quiet-input::placeholder { color: var(--text-dim); }
        .quiet-input:focus {
            border-color: rgba(255, 255, 255, 0.22);
            background: rgba(255, 255, 255, 0.05);
        }
        .seg-tabs {
            display: flex;
            gap: 4px;
            padding: 2px;
            background: rgba(255, 255, 255, 0.03);
            border-radius: 8px;
        }
        .seg-tab {
            flex: 1;
            height: 26px;
            border: none;
            border-radius: 6px;
            background: transparent;
            color: var(--text-dim);
            font-size: 0.72rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.14s ease;
        }
        .seg-tab.active {
            background: var(--bg-surface);
            color: var(--text-strong);
        }
        .session-list {
            flex: 1;
            overflow-y: auto;
            padding: 4px 8px 12px;
            display: flex;
            flex-direction: column;
            gap: 2px;
            scrollbar-width: thin;
            scrollbar-color: rgba(255, 255, 255, 0.1) transparent;
        }
        .session-row {
            padding: 8px 10px;
            border-radius: 9px;
            cursor: pointer;
            position: relative;
            transition: background 0.12s ease;
        }
        .session-row:hover { background: rgba(255, 255, 255, 0.045); }
        .session-row.active { background: rgba(255, 255, 255, 0.085); }
        .session-title {
            font-size: 0.81rem;
            font-weight: 500;
            color: var(--text);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            padding-right: 42px;
        }
        .session-row.active .session-title {
            color: var(--text-strong);
            font-weight: 600;
        }
        .session-sub {
            font-size: 0.69rem;
            color: var(--text-dim);
            margin-top: 2px;
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .session-hover-acts {
            position: absolute;
            top: 7px;
            right: 6px;
            display: flex;
            gap: 2px;
            opacity: 0;
            transition: opacity 0.12s ease;
        }
        .session-row:hover .session-hover-acts,
        .session-row.active .session-hover-acts {
            opacity: 1;
        }
        .icon-btn-xs {
            width: 22px;
            height: 22px;
            border-radius: 6px;
            border: none;
            background: transparent;
            color: var(--text-muted);
            font-size: 0.7rem;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .icon-btn-xs:hover { background: rgba(255, 255, 255, 0.09); color: var(--text-strong); }
        .icon-btn-xs.del:hover { color: #fda4af; background: rgba(244, 63, 94, 0.16); }

        .rail-footer {
            padding: 10px 14px;
            border-top: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 0.72rem;
            color: var(--text-dim);
            flex-shrink: 0;
        }
        .status-dot-row {
            display: inline-flex;
            align-items: center;
            gap: 6px;
        }
        .status-dot {
            width: 7px;
            height: 7px;
            border-radius: 50%;
            background: var(--accent);
        }
        .status-dot.off { background: var(--rose); }

        /* ── CENTER FOCUS READING WORKSPACE ── */
        .center-stage {
            display: flex;
            flex-direction: column;
            min-width: 0;
            height: 100vh;
            background: var(--bg-canvas);
            position: relative;
        }

        /* SINGLE-ROW CALM TOPBAR (54px, NEVER WRAPS!) */
        .topbar {
            height: 54px;
            padding: 0 18px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            flex-shrink: 0;
            background: rgba(19, 21, 27, 0.92);
            backdrop-filter: blur(12px);
            z-index: 20;
        }
        .topbar-left {
            display: flex;
            align-items: center;
            gap: 8px;
            min-width: 0;
            flex: 1;
        }
        .topbar-right {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-shrink: 0;
            position: relative;
        }
        .ghost-btn {
            height: 32px;
            padding: 0 10px;
            border-radius: 8px;
            border: 1px solid transparent;
            background: transparent;
            color: var(--text-muted);
            font-size: 0.79rem;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            text-decoration: none;
            white-space: nowrap;
            transition: background 0.14s ease, color 0.14s ease, border-color 0.14s ease;
        }
        .ghost-btn:hover {
            background: rgba(255, 255, 255, 0.06);
            color: var(--text-strong);
        }
        .ghost-btn.active {
            background: var(--bg-surface);
            border-color: var(--border-strong);
            color: var(--text-strong);
        }
        .ghost-btn.icon-only {
            width: 32px;
            padding: 0;
            justify-content: center;
        }
        .course-select-minimal {
            appearance: none;
            -webkit-appearance: none;
            background: transparent;
            border: 1px solid transparent;
            border-radius: 8px;
            color: var(--text-strong);
            font-family: inherit;
            font-size: 0.88rem;
            font-weight: 700;
            letter-spacing: -0.01em;
            padding: 5px 24px 5px 8px;
            max-width: 340px;
            cursor: pointer;
            outline: none;
            text-overflow: ellipsis;
            background-image: url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='12' height='12' viewBox='0 0 24 24' fill='none' stroke='%2398a2b3' stroke-width='2.4' stroke-linecap='round' stroke-linejoin='round'%3E%3Cpolyline points='6 9 12 15 18 9'/%3E%3C/svg%3E");
            background-repeat: no-repeat;
            background-position: right 7px center;
            transition: background-color 0.14s ease;
        }
        .course-select-minimal:hover,
        .course-select-minimal:focus {
            background-color: rgba(255, 255, 255, 0.05);
        }
        .course-select-minimal option {
            background: #171a22;
            color: #f8fafc;
        }
        .exam-radar-dot-btn {
            height: 26px;
            padding: 0 9px;
            border-radius: 999px;
            border: 1px solid rgba(245, 158, 11, 0.28);
            background: rgba(245, 158, 11, 0.09);
            color: #fcd34d;
            font-size: 0.71rem;
            font-weight: 600;
            cursor: pointer;
            display: none;
            align-items: center;
            gap: 5px;
            white-space: nowrap;
        }
        .exam-radar-dot-btn:hover { background: rgba(245, 158, 11, 0.16); }
        .badge-count {
            font-size: 0.69rem;
            font-weight: 700;
            padding: 1px 6px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.07);
            color: var(--text-muted);
        }
        .badge-count.pinned {
            background: var(--accent-soft);
            color: var(--accent-text);
        }
        .amber-notif-dot {
            width: 6px;
            height: 6px;
            border-radius: 50%;
            background: var(--amber);
            display: none;
        }
        .amber-notif-dot.show { display: inline-block; }

        /* ── QUIET UTILITIES POPOVER MENU (`⋯`) ── */
        .tools-popover {
            position: absolute;
            top: 40px;
            right: 0;
            width: 268px;
            background: #181b24;
            border: 1px solid var(--border-strong);
            border-radius: 14px;
            padding: 8px;
            box-shadow: 0 18px 46px rgba(0, 0, 0, 0.55);
            display: none;
            flex-direction: column;
            gap: 2px;
            z-index: 60;
        }
        .tools-popover.open { display: flex; }
        .pop-section-label {
            font-size: 0.67rem;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            color: var(--text-dim);
            padding: 6px 10px 4px;
        }
        .pop-select {
            width: calc(100% - 12px);
            margin: 2px 6px 6px;
            height: 32px;
            padding: 0 8px;
            border-radius: 8px;
            background: var(--bg-canvas);
            border: 1px solid var(--border-strong);
            color: var(--text);
            font-size: 0.77rem;
            outline: none;
        }
        .pop-divider {
            height: 1px;
            background: var(--border);
            margin: 5px 4px;
        }
        .pop-item {
            width: 100%;
            padding: 8px 10px;
            border-radius: 8px;
            border: none;
            background: transparent;
            color: var(--text);
            font-size: 0.8rem;
            font-weight: 500;
            text-align: left;
            text-decoration: none;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            transition: background 0.12s ease;
        }
        .pop-item:hover { background: rgba(255, 255, 255, 0.06); }
        .pop-item small { color: var(--text-dim); font-size: 0.71rem; }

        /* ── EDITORIAL CHAT & READING CANVAS ── */
        .chat-scroll {
            flex: 1;
            overflow-y: auto;
            padding: 28px 24px 28px;
            scrollbar-width: thin;
            scrollbar-color: rgba(255, 255, 255, 0.12) transparent;
        }
        .chat-scroll::-webkit-scrollbar { width: 6px; }
        .chat-scroll::-webkit-scrollbar-thumb { background: rgba(255, 255, 255, 0.12); border-radius: 99px; }

        /* Welcome Launchpad (Calm & Centered) */
        .launchpad {
            max-width: 720px;
            margin: 4vh auto 0;
            display: flex;
            flex-direction: column;
            gap: 24px;
        }
        .welcome-head {
            text-align: center;
            padding: 8px 12px;
        }
        .welcome-emblem {
            width: 44px;
            height: 44px;
            border-radius: 13px;
            background: var(--accent-soft);
            color: var(--accent-text);
            font-size: 1.35rem;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 14px;
        }
        .welcome-head h2 {
            font-size: 1.55rem;
            font-weight: 750;
            color: var(--text-strong);
            letter-spacing: -0.025em;
            margin-bottom: 8px;
        }
        .welcome-head p {
            font-size: 0.88rem;
            color: var(--text-muted);
            line-height: 1.6;
            max-width: 540px;
            margin: 0 auto;
        }
        .welcome-meta-line {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            margin-top: 12px;
            font-size: 0.75rem;
            color: var(--text-dim);
        }
        .starter-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 10px;
        }
        .starter-card {
            padding: 15px 16px;
            border-radius: 13px;
            border: 1px solid var(--border);
            background: var(--bg-surface);
            text-align: left;
            cursor: pointer;
            transition: background 0.14s ease, border-color 0.14s ease, transform 0.14s ease;
        }
        .starter-card:hover {
            background: var(--bg-surface-hover);
            border-color: var(--border-strong);
            transform: translateY(-1px);
        }
        .starter-card strong {
            display: block;
            font-size: 0.85rem;
            font-weight: 650;
            color: var(--text-strong);
            margin-bottom: 4px;
        }
        .starter-card span {
            display: block;
            font-size: 0.76rem;
            color: var(--text-muted);
            line-height: 1.4;
        }

        /* Messages Stream */
        .messages-column {
            max-width: 780px;
            margin: 0 auto;
            display: flex;
            flex-direction: column;
            gap: 26px;
        }
        .msg-row.user {
            display: flex;
            justify-content: flex-end;
        }
        .user-bubble {
            max-width: 78%;
            padding: 11px 16px;
            border-radius: 16px 16px 4px 16px;
            background: var(--bg-surface);
            border: 1px solid var(--border);
            color: var(--text-strong);
            font-size: 0.92rem;
            line-height: 1.55;
            word-break: break-word;
        }
        .user-bubble p { margin: 0; }

        .msg-row.assistant {
            display: flex;
            flex-direction: column;
        }
        .assistant-wrap {
            width: 100%;
        }
        .assistant-meta {
            display: flex;
            align-items: center;
            gap: 8px;
            margin-bottom: 8px;
            font-size: 0.74rem;
            color: var(--text-dim);
        }
        .assistant-name {
            font-weight: 700;
            color: var(--text-muted);
            display: inline-flex;
            align-items: center;
            gap: 5px;
        }
        .assistant-name i {
            font-style: normal;
            color: var(--accent-text);
        }

        /* Editorial Markdown Typography */
        .md-body {
            font-size: 0.95rem;
            line-height: 1.74;
            color: var(--text);
        }
        .md-body h1, .md-body h2, .md-body h3 {
            color: var(--text-strong);
            font-weight: 700;
            letter-spacing: -0.015em;
            margin: 18px 0 8px;
        }
        .md-body h1 { font-size: 1.24rem; }
        .md-body h2 { font-size: 1.08rem; }
        .md-body h3 { font-size: 0.98rem; }
        .md-body p { margin: 0 0 11px; }
        .md-body p:last-child { margin-bottom: 0; }
        .md-body ul, .md-body ol { margin: 6px 0 12px 22px; }
        .md-body li { margin-bottom: 5px; }
        .md-body strong { color: var(--text-strong); font-weight: 650; }
        .md-body code {
            font-family: var(--mono);
            font-size: 0.84em;
            background: rgba(255, 255, 255, 0.065);
            padding: 2px 6px;
            border-radius: 5px;
            color: #d8dee9;
        }
        .md-body pre {
            background: #0d0f14;
            border: 1px solid var(--border);
            border-radius: 11px;
            padding: 13px 15px;
            overflow-x: auto;
            margin: 12px 0;
        }
        .md-body pre code {
            background: transparent;
            padding: 0;
            font-size: 0.82rem;
            line-height: 1.55;
            color: #e2e8f0;
        }
        .md-body blockquote {
            border-left: 2px solid var(--accent);
            padding: 6px 14px;
            margin: 10px 0;
            color: var(--text-muted);
            background: rgba(255, 255, 255, 0.02);
            border-radius: 0 8px 8px 0;
        }
        .md-body table {
            width: 100%;
            border-collapse: collapse;
            margin: 12px 0;
            font-size: 0.84rem;
        }
        .md-body th, .md-body td {
            border: 1px solid var(--border);
            padding: 8px 10px;
            text-align: left;
        }
        .md-body th {
            background: rgba(255, 255, 255, 0.04);
            color: var(--text-strong);
            font-weight: 600;
        }
        .inline-cite {
            display: inline-block;
            font-size: 0.74rem;
            font-weight: 600;
            padding: 0 6px;
            margin: 0 2px;
            border-radius: 5px;
            background: rgba(255, 255, 255, 0.06);
            color: var(--accent-text);
            vertical-align: baseline;
        }

        /* ── PIC GET: CLEAN 2-IMAGE VISUAL STRIP ── */
        .pic-strip-wrap {
            margin-top: 14px;
        }
        .pic-loading-bar {
            display: inline-flex;
            align-items: center;
            gap: 8px;
            font-size: 0.76rem;
            color: var(--text-dim);
            padding: 6px 10px;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.03);
            border: 1px solid var(--border);
        }
        .pic-spinner {
            width: 12px;
            height: 12px;
            border-radius: 50%;
            border: 2px solid rgba(255, 255, 255, 0.14);
            border-top-color: var(--accent);
            animation: spin 0.75s linear infinite;
        }
        @keyframes spin { to { transform: rotate(360deg); } }

        .pic-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }
        .pic-card {
            border-radius: 12px;
            border: 1px solid var(--border);
            background: var(--bg-surface);
            overflow: hidden;
            cursor: pointer;
            transition: border-color 0.15s ease, transform 0.15s ease;
            display: flex;
            flex-direction: column;
        }
        .pic-card:hover {
            border-color: var(--border-strong);
            transform: translateY(-1px);
        }
        .pic-frame {
            width: 100%;
            aspect-ratio: 16 / 10;
            background: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: hidden;
            position: relative;
        }
        .pic-frame.photo-dark {
            background: #0e1015;
        }
        .pic-frame img {
            width: 100%;
            height: 100%;
            object-fit: contain;
            display: block;
        }
        .pic-meta {
            padding: 8px 11px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            background: var(--bg-surface);
            border-top: 1px solid var(--border);
        }
        .pic-caption {
            font-size: 0.74rem;
            color: var(--text-muted);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            min-width: 0;
        }
        .pic-badge {
            font-size: 0.66rem;
            font-weight: 700;
            padding: 2px 7px;
            border-radius: 6px;
            background: rgba(255, 255, 255, 0.06);
            color: var(--text-muted);
            white-space: nowrap;
            flex-shrink: 0;
        }
        .pic-badge.slide {
            background: var(--accent-soft);
            color: var(--accent-text);
        }

        /* ── SUBTLE FOOTER BAR (SOURCES + ON-DEMAND PIC GET + JSON) ── */
        .msg-foot-bar {
            margin-top: 12px;
            padding-top: 10px;
            border-top: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .sources-inline {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
        }
        .source-link {
            display: inline-flex;
            align-items: center;
            gap: 5px;
            padding: 3px 8px;
            border-radius: 6px;
            background: rgba(255, 255, 255, 0.035);
            border: 1px solid var(--border);
            color: var(--text-muted);
            font-size: 0.72rem;
            text-decoration: none;
            max-width: 240px;
            transition: background 0.14s ease, color 0.14s ease;
        }
        .source-link:hover {
            background: rgba(255, 255, 255, 0.075);
            color: var(--text-strong);
        }
        .source-link span {
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
        }
        .source-link small {
            font-size: 0.64rem;
            color: var(--text-dim);
            text-transform: uppercase;
            font-weight: 700;
        }
        .msg-actions-quiet {
            display: flex;
            align-items: center;
            gap: 6px;
        }
        .quiet-act-btn {
            padding: 3px 8px;
            border-radius: 6px;
            border: 1px solid var(--border);
            background: transparent;
            color: var(--text-dim);
            font-size: 0.71rem;
            font-weight: 600;
            cursor: pointer;
            transition: all 0.14s ease;
        }
        .quiet-act-btn:hover {
            background: rgba(255, 255, 255, 0.06);
            color: var(--text-strong);
        }

        /* ── QUIZ CARD (REFINED EDITORIAL STYLE) ── */
        .quiz-card {
            background: var(--bg-surface);
            border: 1px solid var(--border-strong);
            border-radius: 15px;
            padding: 18px 20px;
        }
        .quiz-banner {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding-bottom: 12px;
            margin-bottom: 14px;
            border-bottom: 1px solid var(--border);
        }
        .quiz-banner h3 {
            font-size: 0.96rem;
            font-weight: 700;
            color: var(--text-strong);
        }
        .quiz-q { margin-bottom: 16px; }
        .quiz-q-title {
            font-size: 0.9rem;
            font-weight: 600;
            color: var(--text-strong);
            margin-bottom: 8px;
            line-height: 1.48;
        }
        .quiz-opts {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }
        .quiz-opt {
            padding: 9px 12px;
            border-radius: 9px;
            border: 1px solid var(--border);
            background: rgba(255, 255, 255, 0.025);
            color: var(--text);
            font-size: 0.84rem;
            text-align: left;
            cursor: pointer;
            display: flex;
            gap: 8px;
            transition: background 0.14s ease, border-color 0.14s ease;
        }
        .quiz-opt:hover:not(:disabled) {
            background: rgba(255, 255, 255, 0.06);
            border-color: var(--border-strong);
        }
        .quiz-opt.selected {
            border-color: var(--accent);
            background: var(--accent-soft);
            color: var(--text-strong);
        }
        .quiz-opt.correct {
            border-color: var(--accent);
            background: rgba(16, 185, 129, 0.18);
            color: #d1fae5;
        }
        .quiz-opt.wrong {
            border-color: var(--rose);
            background: rgba(244, 63, 94, 0.16);
            color: #fecdd3;
        }
        .quiz-exp {
            margin-top: 8px;
            padding: 9px 12px;
            border-radius: 8px;
            background: rgba(255, 255, 255, 0.03);
            font-size: 0.8rem;
            color: var(--text-muted);
            line-height: 1.5;
        }
        .quiz-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding-top: 10px;
            border-top: 1px solid var(--border);
            flex-wrap: wrap;
        }
        .btn-primary-calm {
            height: 34px;
            padding: 0 14px;
            border-radius: 9px;
            border: none;
            background: var(--accent);
            color: #052e1e;
            font-size: 0.81rem;
            font-weight: 700;
            cursor: pointer;
            transition: filter 0.14s ease;
        }
        .btn-primary-calm:hover:not(:disabled) { filter: brightness(1.08); }
        .btn-primary-calm:disabled { opacity: 0.45; cursor: not-allowed; }
        .quiz-score-pill {
            font-size: 0.82rem;
            font-weight: 700;
            color: var(--accent-text);
        }

        /* ── CALM FLOATING COMPOSER ── */
        .composer-shell {
            padding: 10px 24px 18px;
            flex-shrink: 0;
            background: linear-gradient(180deg, rgba(19, 21, 27, 0), var(--bg-canvas) 22%);
        }
        .composer-inner {
            max-width: 780px;
            margin: 0 auto;
        }
        .pinned-docs-bar {
            display: none;
            align-items: center;
            flex-wrap: wrap;
            gap: 6px;
            margin-bottom: 8px;
        }
        .pinned-chip {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 3px 9px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent-text);
            font-size: 0.72rem;
            font-weight: 600;
        }
        .pinned-chip button {
            border: none;
            background: transparent;
            color: inherit;
            cursor: pointer;
            font-size: 0.85rem;
            line-height: 1;
        }
        .composer-card {
            background: var(--bg-input);
            border: 1px solid var(--border-strong);
            border-radius: 16px;
            padding: 11px 13px 9px;
            box-shadow: 0 10px 30px rgba(0, 0, 0, 0.25);
            transition: border-color 0.16s ease;
        }
        .composer-card:focus-within {
            border-color: rgba(255, 255, 255, 0.26);
        }
        #promptInput {
            width: 100%;
            background: transparent;
            border: none;
            outline: none;
            resize: none;
            color: var(--text-strong);
            font-family: inherit;
            font-size: 0.92rem;
            line-height: 1.5;
            max-height: 170px;
            min-height: 24px;
        }
        #promptInput::placeholder { color: var(--text-dim); }
        .composer-toolbar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            margin-top: 8px;
            padding-top: 6px;
            border-top: 1px solid rgba(255, 255, 255, 0.045);
        }
        .composer-tools-left {
            display: flex;
            align-items: center;
            gap: 6px;
            flex-wrap: wrap;
        }
        .tool-pill {
            height: 28px;
            padding: 0 10px;
            border-radius: 8px;
            border: 1px solid var(--border);
            background: rgba(255, 255, 255, 0.03);
            color: var(--text-muted);
            font-size: 0.74rem;
            font-weight: 600;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            gap: 5px;
            transition: all 0.14s ease;
        }
        .tool-pill:hover:not(:disabled) {
            background: rgba(255, 255, 255, 0.07);
            color: var(--text-strong);
        }
        .tool-pill.active {
            border-color: rgba(16, 185, 129, 0.36);
            background: var(--accent-soft);
            color: var(--accent-text);
        }
        .tool-pill:disabled { opacity: 0.45; cursor: not-allowed; }
        .composer-right {
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .latency-hint {
            font-size: 0.7rem;
            color: var(--text-dim);
        }
        .btn-send-calm {
            width: 32px;
            height: 32px;
            border-radius: 9px;
            border: none;
            background: var(--accent);
            color: #052e1e;
            font-size: 0.96rem;
            font-weight: 800;
            cursor: pointer;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            transition: filter 0.14s ease, transform 0.12s ease;
        }
        .btn-send-calm:hover:not(:disabled) { filter: brightness(1.08); transform: translateY(-1px); }
        .btn-send-calm:disabled { opacity: 0.4; cursor: not-allowed; }

        /* ── RIGHT DOCS SLIDE-OVER DRAWER (HIDDEN UNTIL OPENED) ── */
        .drawer-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(0, 0, 0, 0.45);
            z-index: 45;
            display: none;
        }
        .drawer-backdrop.open { display: block; }
        .right-drawer {
            position: fixed;
            top: 0;
            right: 0;
            bottom: 0;
            width: 340px;
            max-width: 92vw;
            background: var(--bg-sidebar);
            border-left: 1px solid var(--border-strong);
            box-shadow: -18px 0 48px rgba(0, 0, 0, 0.5);
            display: flex;
            flex-direction: column;
            transform: translateX(100%);
            transition: transform 0.2s cubic-bezier(0.22, 1, 0.36, 1);
            z-index: 50;
        }
        .right-drawer.open { transform: translateX(0); }
        .drawer-head {
            padding: 14px 16px 12px;
            border-bottom: 1px solid var(--border);
            display: flex;
            flex-direction: column;
            gap: 9px;
        }
        .drawer-title-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            font-size: 0.88rem;
            font-weight: 700;
            color: var(--text-strong);
        }
        .doc-list {
            flex: 1;
            overflow-y: auto;
            padding: 10px 12px 16px;
            display: flex;
            flex-direction: column;
            gap: 7px;
        }
        .doc-item {
            padding: 10px 11px;
            border-radius: 10px;
            border: 1px solid var(--border);
            background: var(--bg-surface);
        }
        .doc-item.pinned {
            border-color: rgba(16, 185, 129, 0.45);
            background: rgba(16, 185, 129, 0.08);
        }
        .doc-item-title {
            font-size: 0.81rem;
            font-weight: 600;
            color: var(--text-strong);
            line-height: 1.35;
        }
        .doc-item-meta {
            font-size: 0.7rem;
            color: var(--text-dim);
            margin-top: 3px;
        }
        .doc-item-actions {
            display: flex;
            gap: 6px;
            margin-top: 8px;
        }
        .btn-doc-mini {
            padding: 3px 8px;
            border-radius: 6px;
            border: 1px solid var(--border);
            background: rgba(255, 255, 255, 0.03);
            color: var(--text-muted);
            font-size: 0.71rem;
            font-weight: 600;
            text-decoration: none;
            cursor: pointer;
        }
        .btn-doc-mini:hover { background: rgba(255, 255, 255, 0.08); color: var(--text-strong); }
        .btn-doc-mini.pin-active {
            border-color: rgba(16, 185, 129, 0.45);
            color: var(--accent-text);
            background: var(--accent-soft);
        }

        /* ── MODALS (JSON INSPECTOR + PIC LIGHTBOX) ── */
        .modal-backdrop {
            position: fixed;
            inset: 0;
            background: rgba(7, 9, 14, 0.78);
            backdrop-filter: blur(8px);
            display: none;
            align-items: center;
            justify-content: center;
            padding: 20px;
            z-index: 80;
        }
        .modal-backdrop.open { display: flex; }
        .modal-card {
            width: 100%;
            max-width: 780px;
            max-height: 84vh;
            background: #161922;
            border: 1px solid var(--border-strong);
            border-radius: 16px;
            display: flex;
            flex-direction: column;
            overflow: hidden;
            box-shadow: 0 24px 64px rgba(0, 0, 0, 0.65);
        }
        .modal-head {
            padding: 14px 18px;
            border-bottom: 1px solid var(--border);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }
        .modal-pre {
            padding: 16px 18px;
            overflow: auto;
            font-family: var(--mono);
            font-size: 0.76rem;
            line-height: 1.55;
            color: #d1d5db;
            white-space: pre-wrap;
            word-break: break-word;
        }
        .lightbox-card {
            max-width: 960px;
            width: auto;
            max-height: 90vh;
        }
        .lightbox-img-wrap {
            padding: 16px;
            background: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            overflow: auto;
            max-height: 74vh;
        }
        .lightbox-img-wrap img {
            max-width: 100%;
            max-height: 70vh;
            object-fit: contain;
            border-radius: 6px;
        }

        @media (max-width: 860px) {
            .studio-shell { grid-template-columns: 1fr; }
            .left-rail {
                position: fixed;
                top: 0;
                left: 0;
                bottom: 0;
                width: 270px;
                transform: translateX(-100%);
                transition: transform 0.2s ease;
                box-shadow: 18px 0 40px rgba(0, 0, 0, 0.5);
            }
            .studio-shell.left-open-mobile .left-rail { transform: translateX(0); }
            .course-select-minimal { max-width: 190px; font-size: 0.82rem; }
            .starter-grid, .pic-grid { grid-template-columns: 1fr; }
            .chat-scroll { padding: 18px 14px; }
            .composer-shell { padding: 8px 12px 14px; }
        }
    </style>
</head>
<body>

<div class="studio-shell" id="studioShell">
    <!-- ── LEFT SIDEBAR: QUIET SESSIONS ── -->
    <aside class="left-rail" id="leftRail">
        <div class="rail-top">
            <a href="/mread/" class="brand-link" title="Cannai • mRead Studio">
                <span class="brand-mark">⬡</span>
                <span class="brand-name">Cannai <small>mRead</small></span>
            </a>
            <button type="button" class="ghost-btn icon-only" onclick="toggleLeftSidebar()" title="Collapse sidebar">✕</button>
        </div>

        <div class="rail-controls">
            <button type="button" class="btn-new-chat" onclick="startNewSession()">
                <span class="plus-ico">＋</span>
                <span>New Session</span>
            </button>
            <input type="text" class="quiet-input" id="sessionSearch" placeholder="Search sessions…" oninput="renderSessionsList()">
            <div class="seg-tabs">
                <button type="button" class="seg-tab active" id="sessFilterAll" onclick="setSessionListFilter('all')">All</button>
                <button type="button" class="seg-tab" id="sessFilterCourse" onclick="setSessionListFilter('course')">This Course</button>
            </div>
        </div>

        <div class="session-list" id="sessionList"></div>

        <div class="rail-footer">
            <span class="status-dot-row">
                <span class="status-dot" id="groqStatusDot"></span>
                <span id="groqStatusText">Checking Groq…</span>
            </span>
            <a href="/" style="color:var(--text-dim);text-decoration:none;font-weight:600;" title="Back to Master Gateway">Gateway ↗</a>
        </div>
    </aside>

    <!-- ── CENTER FOCUS WORKSPACE ── -->
    <main class="center-stage">
        <header class="topbar">
            <div class="topbar-left">
                <button type="button" class="ghost-btn icon-only" id="sidebarToggleBtn" onclick="toggleLeftSidebar()" title="Toggle sessions sidebar">
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>

                <select id="courseSelect" class="course-select-minimal" onchange="onCourseFilterChange(this.value)" title="Select course knowledge scope"></select>

                <button type="button" class="exam-radar-dot-btn" id="examRadarBtn" onclick="openExamRadarModal()" title="Active lecturer exam tips &amp; past-test steering">
                    <span>🎯</span>
                    <span id="examRadarText">Exam Radar</span>
                </button>
            </div>

            <div class="topbar-right">
                <button type="button" class="ghost-btn" id="docsToggleBtn" onclick="toggleRightDrawer()" title="Browse &amp; pin course context documents">
                    <span>Docs</span>
                    <span class="badge-count" id="docsCountBadge">0</span>
                </button>

                <button type="button" class="ghost-btn icon-only" id="toolsMenuBtn" onclick="toggleToolsMenu(event)" title="Model, Sync, QR Pair &amp; Utilities">
                    <span class="amber-notif-dot" id="syncNotifDot"></span>
                    <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
                </button>

                <!-- Quiet Utilities Popover (replaces 8 cluttered HUD buttons!) -->
                <div class="tools-popover" id="toolsPopover" onclick="event.stopPropagation()">
                    <div class="pop-section-label">Groq Model</div>
                    <select id="modelSelect" class="pop-select" onchange="onModelChange(this.value)"></select>

                    <div class="pop-divider"></div>
                    <div class="pop-section-label">Knowledge &amp; Tools</div>
                    <button type="button" class="pop-item" id="reindexBtn" onclick="triggerReindex()">
                        <span>⟳ <span id="reindexLabel">Sync Course JSONs</span></span>
                        <small id="scopeStatsText">-- docs</small>
                    </button>
                    <button type="button" class="pop-item" onclick="closeToolsMenu(); openCourseJsonModal()">
                        <span>{ } Inspect Course JSON</span>
                        <small>Schema</small>
                    </button>
                    <button type="button" class="pop-item" onclick="closeToolsMenu(); exportActiveSessionMarkdown()">
                        <span>↓ Export Session</span>
                        <small>.md</small>
                    </button>

                    <div class="pop-divider"></div>
                    <div class="pop-section-label">Devices &amp; Links</div>
                    <button type="button" class="pop-item" onclick="closeToolsMenu(); window.GatewayQrModal && GatewayQrModal.open({ app: 'mread', title: 'Cannai mRead', accent: '#10b981', desc: 'Scan from mRead Android APK to auto-configure LAN sync URL &amp; token — zero copying.' })">
                        <span>📷 Pair Phone (QR)</span>
                        <small>LAN</small>
                    </button>
                    <a href="/mread/download_apk.php" class="pop-item" onclick="closeToolsMenu()">
                        <span>📱 Android APK</span>
                        <small>Download</small>
                    </a>
                    <a href="/reader/" class="pop-item" onclick="closeToolsMenu()">
                        <span>📚 Open iLearn</span>
                        <small>↗</small>
                    </a>
                    <a href="/" class="pop-item" onclick="closeToolsMenu()">
                        <span>⌂ Gateway Hub</span>
                        <small>↗</small>
                    </a>
                </div>
            </div>
        </header>

        <section class="chat-scroll" id="chatScroll"></section>

        <footer class="composer-shell">
            <div class="composer-inner">
                <div class="pinned-docs-bar" id="pinnedDocsBar"></div>
                <div class="composer-card">
                    <textarea id="promptInput" rows="1" placeholder="Ask Cannai anything about your course notes…"></textarea>
                    <div class="composer-toolbar">
                        <div class="composer-tools-left">
                            <button type="button" class="tool-pill active" id="picModeBtn" onclick="cyclePicMode()" title="Pic Get: return 2 relevant Course Slides / Web Diagrams with answers">
                                <span>🖼</span>
                                <span id="picModeLabel">Pics: Auto</span>
                            </button>
                            <button type="button" class="tool-pill" id="quickQuizBtn" onclick="generateQuickQuiz()" title="Generate a 5-question grounded MCQ quiz">
                                <span>⚡ 5Q Quiz</span>
                            </button>
                        </div>
                        <div class="composer-right">
                            <span class="latency-hint" id="latencyBadge"></span>
                            <button type="button" class="btn-send-calm" id="sendBtn" onclick="sendChatPrompt()" title="Send (Enter)">↑</button>
                        </div>
                    </div>
                </div>
            </div>
        </footer>
    </main>
</div>

<!-- ── SLIDE-OVER COURSE DOCS DRAWER (CLOSED BY DEFAULT) ── -->
<div class="drawer-backdrop" id="drawerBackdrop" onclick="toggleRightDrawer(false)"></div>
<aside class="right-drawer" id="rightDrawer">
    <div class="drawer-head">
        <div class="drawer-title-row">
            <span>Course Documents</span>
            <button type="button" class="ghost-btn icon-only" onclick="toggleRightDrawer(false)">✕</button>
        </div>
        <input type="text" class="quiet-input" id="docSearchInput" placeholder="Filter documents…" oninput="renderCourseDocs()">
        <div style="display:flex;justify-content:space-between;align-items:center;font-size:0.72rem;color:var(--text-dim);">
            <span id="rightDrawerMeta">Loading…</span>
            <button type="button" class="btn-doc-mini" id="clearPinsBtn" style="display:none;" onclick="clearPinnedDocs()">Clear pins</button>
        </div>
    </div>
    <div class="doc-list" id="courseDocList"></div>
</aside>

<!-- ── JSON / EXAM RADAR INSPECTOR MODAL ── -->
<div class="modal-backdrop" id="jsonModal" onclick="if (event.target === this) closeJsonModal()">
    <div class="modal-card">
        <div class="modal-head">
            <div>
                <strong id="jsonModalTitle" style="font-size:0.92rem;color:var(--text-strong);">Course JSON Schema</strong>
                <div id="jsonModalSub" style="font-size:0.73rem;color:var(--text-muted);margin-top:2px;"></div>
            </div>
            <button type="button" class="ghost-btn" onclick="closeJsonModal()">Close ✕</button>
        </div>
        <pre class="modal-pre" id="jsonModalPre"></pre>
    </div>
</div>

<!-- ── PIC GET FULLSCREEN ZOOM LIGHTBOX ── -->
<div class="modal-backdrop" id="picLightbox" onclick="if (event.target === this) closePicLightbox()">
    <div class="modal-card lightbox-card">
        <div class="modal-head">
            <div style="min-width:0;">
                <strong id="lbTitle" style="font-size:0.9rem;color:var(--text-strong);">Visual Reference</strong>
                <div id="lbCaption" style="font-size:0.74rem;color:var(--text-muted);margin-top:2px;"></div>
            </div>
            <div style="display:flex;gap:8px;align-items:center;flex-shrink:0;">
                <a id="lbOpenLink" href="#" target="_blank" rel="noopener" class="ghost-btn">Open Source ↗</a>
                <button type="button" class="ghost-btn" onclick="closePicLightbox()">Close ✕</button>
            </div>
        </div>
        <div class="lightbox-img-wrap">
            <img id="lbImage" src="" alt="" />
        </div>
    </div>
</div>

<script>
const state = {
    catalogSummary: {},
    courses: [],
    models: [],
    sessions: [],
    activeSessionId: null,
    activeMessages: [],
    courseFilter: '__ALL__',
    model: 'qwen/qwen3.8-27b',
    sessionListFilter: 'all',
    courseDocs: [],
    pinnedDocIds: [],
    isStreaming: false,
    msgSchemas: {},
    picMode: localStorage.getItem('mread_pic_mode') || 'auto', // 'auto' | 'always' | 'off'
    rightOpen: false,
    leftCollapsed: false,
};

const URL_PARAMS = new URLSearchParams(window.location.search);

function escHtml(s) {
    return String(s ?? '').replace(/[&<>"']/g, c => ({
        '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
    }[c]));
}

function renderMarkdownSafe(md) {
    const src = String(md || '').replace(/\r\n/g, '\n');
    const blocks = [];
    let text = src.replace(/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/g, (_, lang, code) => {
        const idx = blocks.length;
        blocks.push(`<pre><code>${escHtml(code.trimEnd())}</code></pre>`);
        return `\x00BLOCK${idx}\x00`;
    });

    const lines = text.split('\n');
    const out = [];
    let inUl = false, inOl = false, inTable = false;

    const closeLists = () => {
        if (inUl) { out.push('</ul>'); inUl = false; }
        if (inOl) { out.push('</ol>'); inOl = false; }
        if (inTable) { out.push('</tbody></table>'); inTable = false; }
    };

    const inlineFmt = (raw) => {
        let s = escHtml(raw);
        s = s.replace(/`([^`]+)`/g, (_, c) => `<code>${c}</code>`);
        s = s.replace(/\[Source:\s*([^\]]+)\]/gi, (_, t) => `<span class="inline-cite">${t}</span>`);
        s = s.replace(/\*\*([^*]+)\*\*/g, '<strong>$1</strong>');
        s = s.replace(/\*([^*\n]+)\*/g, '<em>$1</em>');
        return s;
    };

    for (let i = 0; i < lines.length; i++) {
        const line = lines[i];
        const bMatch = line.trim().match(/^\x00BLOCK(\d+)\x00$/);
        if (bMatch) {
            closeLists();
            out.push(blocks[parseInt(bMatch[1], 10)] || '');
            continue;
        }
        if (line.trim() === '') {
            closeLists();
            continue;
        }
        if (/^###\s+/.test(line)) {
            closeLists();
            out.push(`<h3>${inlineFmt(line.replace(/^###\s+/, ''))}</h3>`);
        } else if (/^##\s+/.test(line)) {
            closeLists();
            out.push(`<h2>${inlineFmt(line.replace(/^##\s+/, ''))}</h2>`);
        } else if (/^#\s+/.test(line)) {
            closeLists();
            out.push(`<h1>${inlineFmt(line.replace(/^#\s+/, ''))}</h1>`);
        } else if (/^>\s*/.test(line)) {
            closeLists();
            out.push(`<blockquote>${inlineFmt(line.replace(/^>\s*/, ''))}</blockquote>`);
        } else if (/^\s*[-*]\s+/.test(line)) {
            if (inOl) { out.push('</ol>'); inOl = false; }
            if (inTable) { out.push('</tbody></table>'); inTable = false; }
            if (!inUl) { out.push('<ul>'); inUl = true; }
            out.push(`<li>${inlineFmt(line.replace(/^\s*[-*]\s+/, ''))}</li>`);
        } else if (/^\s*\d+\.\s+/.test(line)) {
            if (inUl) { out.push('</ul>'); inUl = false; }
            if (inTable) { out.push('</tbody></table>'); inTable = false; }
            if (!inOl) { out.push('<ol>'); inOl = true; }
            out.push(`<li>${inlineFmt(line.replace(/^\s*\d+\.\s+/, ''))}</li>`);
        } else if (/^\s*\|.+\|\s*$/.test(line)) {
            if (/^\s*\|[\s:-]+\|/.test(line) && !/[a-z0-9]/i.test(line)) continue;
            const cells = line.trim().slice(1, -1).split('|').map(c => c.trim());
            if (!inTable) {
                if (inUl) { out.push('</ul>'); inUl = false; }
                if (inOl) { out.push('</ol>'); inOl = false; }
                inTable = true;
                out.push('<table><thead><tr>' + cells.map(c => `<th>${inlineFmt(c)}</th>`).join('') + '</tr></thead><tbody>');
            } else {
                out.push('<tr>' + cells.map(c => `<td>${inlineFmt(c)}</td>`).join('') + '</tr>');
            }
        } else {
            closeLists();
            out.push(`<p>${inlineFmt(line)}</p>`);
        }
    }
    closeLists();
    return out.join('\n').replace(/\x00BLOCK(\d+)\x00/g, (_, idx) => blocks[parseInt(idx, 10)] || '');
}

async function apiGet(action, params = {}) {
    const qs = new URLSearchParams({ action, ...params });
    const res = await fetch('/mread/api.php?' + qs.toString(), { cache: 'no-store' });
    return res.json();
}

async function apiPost(action, body = {}) {
    const res = await fetch('/mread/api.php?action=' + encodeURIComponent(action), {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    });
    return res.json();
}

function updatePicModeUi() {
    const btn = document.getElementById('picModeBtn');
    const lbl = document.getElementById('picModeLabel');
    if (state.picMode === 'always') {
        btn.classList.add('active');
        lbl.textContent = 'Pics: Always (2)';
    } else if (state.picMode === 'off') {
        btn.classList.remove('active');
        lbl.textContent = 'Pics: Off';
    } else {
        btn.classList.add('active');
        lbl.textContent = 'Pics: Auto';
    }
}

function cyclePicMode() {
    const order = ['auto', 'always', 'off'];
    state.picMode = order[(order.indexOf(state.picMode) + 1) % order.length];
    localStorage.setItem('mread_pic_mode', state.picMode);
    updatePicModeUi();
}

function toggleToolsMenu(e) {
    if (e) e.stopPropagation();
    document.getElementById('toolsPopover').classList.toggle('open');
}
function closeToolsMenu() {
    document.getElementById('toolsPopover').classList.remove('open');
}
document.addEventListener('click', () => closeToolsMenu());
document.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
        closeToolsMenu();
        closeJsonModal();
        closePicLightbox();
        toggleRightDrawer(false);
    }
});

async function bootstrapMRead() {
    updatePicModeUi();
    const data = await apiGet('bootstrap');
    if (!data.ok) return;

    state.catalogSummary = data.catalog_summary || {};
    state.courses = data.courses || [];
    state.models = data.models || [];
    state.sessions = data.sessions || [];
    state.model = data.default_model || (state.models[0]?.id || 'qwen/qwen3.8-27b');

    const dot = document.getElementById('groqStatusDot');
    const txt = document.getElementById('groqStatusText');
    if (data.groq_configured) {
        dot.classList.remove('off');
        txt.textContent = 'Groq ready';
    } else {
        dot.classList.add('off');
        txt.textContent = 'Missing API key';
    }

    const syncDot = document.getElementById('syncNotifDot');
    const reindexLabel = document.getElementById('reindexLabel');
    if (data.needs_reindex) {
        syncDot.classList.add('show');
        reindexLabel.textContent = 'New Docs • Sync';
    } else {
        syncDot.classList.remove('show');
        reindexLabel.textContent = 'Sync Course JSONs';
    }

    populateSelectors();

    const reqCourse = URL_PARAMS.get('course');
    const reqDoc = URL_PARAMS.get('doc');
    if (reqCourse) {
        const match = state.courses.find(c =>
            c.slug.toLowerCase() === reqCourse.toLowerCase() ||
            c.course.toLowerCase() === reqCourse.toLowerCase()
        );
        if (match) state.courseFilter = match.slug;
    }
    if (reqDoc) state.pinnedDocIds = [reqDoc];
    document.getElementById('courseSelect').value = state.courseFilter;

    renderSessionsList();
    await loadCourseDocs();

    if (!reqCourse && !reqDoc && state.sessions.length > 0) {
        await openSession(state.sessions[0].id);
    } else {
        renderChatWorkspace();
    }
}

function populateSelectors() {
    const cSel = document.getElementById('courseSelect');
    const opts = [`<option value="__ALL__">All Courses</option>`];
    for (const c of state.courses) {
        opts.push(`<option value="${escHtml(c.slug)}">${escHtml(c.course)}</option>`);
    }
    cSel.innerHTML = opts.join('');

    const mSel = document.getElementById('modelSelect');
    mSel.innerHTML = state.models.map(m =>
        `<option value="${escHtml(m.id)}">${escHtml(m.label)}</option>`
    ).join('');
    mSel.value = state.model;
}

function getActiveCourseMeta() {
    if (state.courseFilter === '__ALL__') {
        return {
            course: 'All Courses',
            slug: '__ALL__',
            doc_count: state.catalogSummary.total_docs || 0,
            text_doc_count: state.catalogSummary.text_docs || 0,
            chunk_count: state.catalogSummary.total_chunks || 0,
            top_keywords: [],
        };
    }
    return state.courses.find(c => c.slug === state.courseFilter) || {
        course: state.courseFilter,
        slug: state.courseFilter,
        doc_count: 0,
        text_doc_count: 0,
        chunk_count: 0,
        top_keywords: [],
    };
}

async function onCourseFilterChange(newSlug) {
    state.courseFilter = newSlug || '__ALL__';
    state.pinnedDocIds = [];
    renderPinnedDocsBar();
    await loadCourseDocs();
    if (state.activeSessionId) {
        const res = await apiPost('update_session', {
            id: state.activeSessionId,
            course_filter: state.courseFilter,
        });
        if (res.ok && res.sessions) {
            state.sessions = res.sessions;
            renderSessionsList();
        }
    }
    if (state.sessionListFilter === 'course') renderSessionsList();
    if (state.activeMessages.length === 0) renderChatWorkspace();
}

function onModelChange(val) {
    state.model = val;
}

async function loadCourseDocs() {
    const res = await apiGet('course_docs', { course: state.courseFilter });
    if (!res.ok) return;
    state.courseDocs = res.docs || [];
    const meta = getActiveCourseMeta();

    document.getElementById('scopeStatsText').textContent =
        `${meta.text_doc_count || 0} docs • ${(meta.chunk_count || 0).toLocaleString()} ch`;
    updateDocsBadge();

    const radarBtn = document.getElementById('examRadarBtn');
    const radarActive = Boolean(meta.exam_radar_active);
    if (radarBtn) {
        radarBtn.style.display = radarActive ? 'inline-flex' : 'none';
        const cnt = Number(meta.exam_radar_count || 0);
        document.getElementById('examRadarText').textContent = cnt > 0 ? `Exam Radar (${cnt})` : 'Exam Radar';
    }
    renderCourseDocs();
}

function updateDocsBadge() {
    const badge = document.getElementById('docsCountBadge');
    if (state.pinnedDocIds.length > 0) {
        badge.classList.add('pinned');
        badge.textContent = `${state.pinnedDocIds.length} pinned`;
    } else {
        badge.classList.remove('pinned');
        badge.textContent = String(state.courseDocs.length || 0);
    }
}

function renderCourseDocs() {
    const el = document.getElementById('courseDocList');
    const q = (document.getElementById('docSearchInput').value || '').trim().toLowerCase();
    const list = state.courseDocs.filter(d =>
        !q ||
        (d.title || '').toLowerCase().includes(q) ||
        (d.course || '').toLowerCase().includes(q) ||
        (d.keywords || []).some(k => k.toLowerCase().includes(q))
    );

    const meta = getActiveCourseMeta();
    document.getElementById('rightDrawerMeta').textContent = `${list.length} docs in ${meta.course}`;
    document.getElementById('clearPinsBtn').style.display = state.pinnedDocIds.length ? 'inline-block' : 'none';

    if (list.length === 0) {
        el.innerHTML = `<div style="padding:20px;text-align:center;color:var(--text-dim);font-size:0.8rem;">No matching documents.</div>`;
        return;
    }

    el.innerHTML = list.map(d => {
        const pinned = state.pinnedDocIds.includes(d.id);
        const wcLabel = d.has_text ? `${(d.word_count || 0).toLocaleString()}w` : 'media';
        return `
            <div class="doc-item ${pinned ? 'pinned' : ''}">
                <div class="doc-item-title">${escHtml(d.title)}</div>
                <div class="doc-item-meta">${escHtml((d.extension || '').toUpperCase())} • ${escHtml(d.source)} • ${escHtml(wcLabel)}</div>
                <div class="doc-item-actions">
                    ${d.has_text ? `<button type="button" class="btn-doc-mini ${pinned ? 'pin-active' : ''}" onclick="togglePinDoc('${escHtml(d.id)}')">${pinned ? '★ Focused' : '☆ Focus'}</button>` : ''}
                    <a href="${escHtml(d.ilearn_url)}" target="_blank" class="btn-doc-mini">Open ↗</a>
                </div>
            </div>
        `;
    }).join('');
}

function togglePinDoc(docId) {
    const idx = state.pinnedDocIds.indexOf(docId);
    if (idx >= 0) {
        state.pinnedDocIds.splice(idx, 1);
    } else {
        if (state.pinnedDocIds.length >= 6) state.pinnedDocIds.shift();
        state.pinnedDocIds.push(docId);
    }
    renderPinnedDocsBar();
    updateDocsBadge();
    renderCourseDocs();
}

function clearPinnedDocs() {
    state.pinnedDocIds = [];
    renderPinnedDocsBar();
    updateDocsBadge();
    renderCourseDocs();
}

function renderPinnedDocsBar() {
    const bar = document.getElementById('pinnedDocsBar');
    if (!state.pinnedDocIds.length) {
        bar.style.display = 'none';
        bar.innerHTML = '';
        return;
    }
    bar.style.display = 'flex';
    const docMap = new Map(state.courseDocs.map(d => [d.id, d]));
    bar.innerHTML = state.pinnedDocIds.map(id => {
        const d = docMap.get(id);
        const title = d ? d.title : id;
        return `<span class="pinned-chip">★ ${escHtml(title.slice(0, 36))} <button type="button" onclick="togglePinDoc('${escHtml(id)}')">×</button></span>`;
    }).join('');
}

function setSessionListFilter(mode) {
    state.sessionListFilter = mode;
    document.getElementById('sessFilterAll').classList.toggle('active', mode === 'all');
    document.getElementById('sessFilterCourse').classList.toggle('active', mode === 'course');
    renderSessionsList();
}

function renderSessionsList() {
    const listEl = document.getElementById('sessionList');
    const q = (document.getElementById('sessionSearch').value || '').trim().toLowerCase();
    const filtered = state.sessions.filter(s => {
        if (state.sessionListFilter === 'course' && s.course_filter !== state.courseFilter) return false;
        if (q && !(`${s.title} ${s.course_label}`).toLowerCase().includes(q)) return false;
        return true;
    });

    if (filtered.length === 0) {
        listEl.innerHTML = `<div style="padding:24px 12px;text-align:center;font-size:0.78rem;color:var(--text-dim);">No saved sessions yet.</div>`;
        return;
    }

    listEl.innerHTML = filtered.map(s => {
        const active = s.id === state.activeSessionId;
        const quizNote = s.last_quiz_score ? ` • ⚡ ${s.last_quiz_score}` : '';
        return `
            <div class="session-row ${active ? 'active' : ''}" onclick="openSession('${escHtml(s.id)}')">
                <div class="session-title">${s.pinned ? '📌 ' : ''}${escHtml(s.title)}</div>
                <div class="session-sub">${escHtml(s.course_label || 'All Courses')} • ${s.message_count || 0} msgs${escHtml(quizNote)}</div>
                <div class="session-hover-acts" onclick="event.stopPropagation()">
                    <button type="button" class="icon-btn-xs" title="Pin/Unpin" onclick="togglePinSession('${escHtml(s.id)}', ${s.pinned ? 0 : 1})">📌</button>
                    <button type="button" class="icon-btn-xs del" title="Delete" onclick="deleteSession('${escHtml(s.id)}')">🗑</button>
                </div>
            </div>
        `;
    }).join('');
}

async function startNewSession() {
    state.activeSessionId = null;
    state.activeMessages = [];
    renderSessionsList();
    renderChatWorkspace();
    document.getElementById('studioShell').classList.remove('left-open-mobile');
    document.getElementById('promptInput').focus();
}

async function openSession(sid) {
    const res = await apiGet('session', { id: sid });
    if (!res.ok) return;
    state.activeSessionId = sid;
    state.activeMessages = res.messages || [];

    const sessCourse = res.session?.course_filter || '__ALL__';
    if (sessCourse !== state.courseFilter) {
        state.courseFilter = sessCourse;
        const sel = document.getElementById('courseSelect');
        if ([...sel.options].some(o => o.value === sessCourse)) {
            sel.value = sessCourse;
        } else {
            state.courseFilter = '__ALL__';
            sel.value = '__ALL__';
        }
        await loadCourseDocs();
    }
    if (res.session?.model) {
        const mSel = document.getElementById('modelSelect');
        if ([...mSel.options].some(o => o.value === res.session.model)) {
            state.model = res.session.model;
            mSel.value = state.model;
        }
    }

    renderSessionsList();
    renderChatWorkspace();
    document.getElementById('studioShell').classList.remove('left-open-mobile');
}

async function togglePinSession(sid, val) {
    const res = await apiPost('update_session', { id: sid, pinned: val });
    if (res.ok) {
        state.sessions = res.sessions || [];
        renderSessionsList();
    }
}

async function deleteSession(sid) {
    const res = await apiPost('delete_session', { id: sid });
    if (res.ok) {
        state.sessions = res.sessions || [];
        if (state.activeSessionId === sid) {
            state.activeSessionId = state.sessions[0]?.id || null;
            if (state.activeSessionId) {
                await openSession(state.activeSessionId);
                return;
            }
            state.activeMessages = [];
            renderChatWorkspace();
        }
        renderSessionsList();
    }
}

function renderChatWorkspace() {
    const container = document.getElementById('chatScroll');
    if (!state.activeMessages.length) {
        const meta = getActiveCourseMeta();
        container.innerHTML = `
            <div class="launchpad">
                <div class="welcome-head">
                    <div class="welcome-emblem">⬡</div>
                    <h2>${escHtml(meta.course)}</h2>
                    <p>Grounded answers from your iLearn notes, with inline lecturer slide &amp; diagram visuals.</p>
                    <div class="welcome-meta-line">
                        <span>${meta.text_doc_count || 0} indexed docs</span>
                        <span>•</span>
                        <span>${(meta.chunk_count || 0).toLocaleString()} chunks</span>
                        ${meta.exam_radar_active ? '<span>•</span><span style="color:#fcd34d;">🎯 Exam Radar active</span>' : ''}
                    </div>
                </div>
                <div class="starter-grid">
                    <button type="button" class="starter-card" onclick="generateQuickQuiz()">
                        <strong>⚡ Quick 5-Question Quiz</strong>
                        <span>Test recall on ${escHtml(meta.course)} with instant grading &amp; explanations</span>
                    </button>
                    <button type="button" class="starter-card" onclick="useStarterPrompt('Give me a clean, structured high-yield revision summary of the core concepts in ${escHtml(meta.course)}.')">
                        <strong>📑 Structured Revision Sheet</strong>
                        <span>Synthesize key definitions, architecture &amp; formulas from your notes</span>
                    </button>
                    <button type="button" class="starter-card" onclick="useStarterPrompt('What key exam themes, past paper questions, or critical diagrams should I master for ${escHtml(meta.course)}?')">
                        <strong>🎯 Exam Themes &amp; Diagrams</strong>
                        <span>Surface high-yield lecturer topics with visual slide references</span>
                    </button>
                    <button type="button" class="starter-card" onclick="useStarterPrompt('Quiz me step by step starting with one foundational question from ${escHtml(meta.course)}.')">
                        <strong>🧠 Guided Socratic Tutor</strong>
                        <span>Calm one-question-at-a-time dialogue grounded in your notes</span>
                    </button>
                </div>
            </div>
        `;
        return;
    }

    state.msgSchemas = {};
    container.innerHTML = `<div class="messages-column">${state.activeMessages.map((m, idx) => renderMessageRowHtml(m, idx)).join('')}</div>`;
    container.scrollTop = container.scrollHeight;
}

function renderPicStripHtml(m, idx) {
    if (m._picsLoading) {
        return `
            <div class="pic-strip-wrap">
                <div class="pic-loading-bar">
                    <span class="pic-spinner"></span>
                    <span>Finding 2 visual references (course slide + diagram)…</span>
                </div>
            </div>
        `;
    }
    const imgs = Array.isArray(m.images) ? m.images : [];
    if (!imgs.length) return '';

    return `
        <div class="pic-strip-wrap">
            <div class="pic-grid">
                ${imgs.slice(0, 2).map((im, picIdx) => {
                    const isSlide = im.source_type === 'pdf_slide' || im.source_type === 'ilearn_image';
                    const isPhoto = im.source_type === 'ilearn_image' || (im.badge === 'Web Image');
                    return `
                        <div class="pic-card" onclick="openPicLightbox(${idx}, ${picIdx})" title="Click to zoom">
                            <div class="pic-frame ${isPhoto ? 'photo-dark' : ''}">
                                <img src="${escHtml(im.url)}" alt="${escHtml(im.title || '')}" loading="lazy" />
                            </div>
                            <div class="pic-meta">
                                <span class="pic-caption">${escHtml(im.caption || im.title || 'Visual reference')}</span>
                                <span class="pic-badge ${isSlide ? 'slide' : ''}">${escHtml(im.badge || 'Visual')}</span>
                            </div>
                        </div>
                    `;
                }).join('')}
            </div>
        </div>
    `;
}

function renderMessageRowHtml(m, idx) {
    if (m.role === 'user') {
        return `
            <div class="msg-row user">
                <div class="user-bubble">${renderMarkdownSafe(m.content)}</div>
            </div>
        `;
    }
    if (m.msg_type === 'quiz' && m.quiz) {
        return renderQuizMessageHtml(m, idx);
    }

    const schemaKey = 'msg_' + (m.id || idx);
    if (m.retrieved_schema) state.msgSchemas[schemaKey] = m.retrieved_schema;

    const citations = Array.isArray(m.citations) ? m.citations : [];
    const hasImages = Array.isArray(m.images) && m.images.length > 0;
    const picsHtml = renderPicStripHtml(m, idx);

    const footHtml = (citations.length || m.retrieved_schema || (!hasImages && !m._picsLoading && m.content)) ? `
        <div class="msg-foot-bar">
            <div class="sources-inline">
                ${citations.map(c => `
                    <a href="${escHtml(c.ilearn_url || ('/reader/?open=' + encodeURIComponent(c.doc_id)))}" target="_blank" class="source-link" title="${escHtml(c.snippet || '')}">
                        <small>${escHtml(c.extension || 'DOC')}</small>
                        <span>${escHtml(c.title)}</span>
                    </a>
                `).join('')}
            </div>
            <div class="msg-actions-quiet">
                ${(!hasImages && !m._picsLoading && m.content) ? `<button type="button" class="quiet-act-btn" onclick="fetchPicsForMessage(${idx}, 'always')">🖼 Get 2 Pics</button>` : ''}
                ${m.retrieved_schema ? `<button type="button" class="quiet-act-btn" onclick="inspectMessageSchema('${schemaKey}')">{ } JSON</button>` : ''}
            </div>
        </div>
    ` : '';

    return `
        <div class="msg-row assistant" data-msg-idx="${idx}">
            <div class="assistant-wrap">
                <div class="assistant-meta">
                    <span class="assistant-name"><i>⬡</i> Cannai</span>
                    <span>•</span>
                    <span>${escHtml(m.model || state.model)}${m.latency_ms ? ' • ' + m.latency_ms + 'ms' : ''}</span>
                </div>
                <div class="md-body">${renderMarkdownSafe(m.content)}</div>
                ${picsHtml}
                ${footHtml}
            </div>
        </div>
    `;
}

function renderQuizMessageHtml(m, msgIdx) {
    const qz = m.quiz;
    const submitted = !!qz.submitted;
    const userAnswers = Array.isArray(qz.user_answers) ? qz.user_answers : [];
    const questions = Array.isArray(qz.questions) ? qz.questions : [];
    const letters = ['A', 'B', 'C', 'D'];

    const qsHtml = questions.map((q, qi) => {
        const chosen = userAnswers[qi] !== undefined ? Number(userAnswers[qi]) : -1;
        const optsHtml = (q.options || []).map((opt, oi) => {
            let cls = 'quiz-opt';
            if (submitted) {
                if (oi === q.correct_index) cls += ' correct';
                else if (oi === chosen && chosen !== q.correct_index) cls += ' wrong';
            } else if (oi === chosen) {
                cls += ' selected';
            }
            return `
                <button type="button" class="${cls}" ${submitted ? 'disabled' : ''} onclick="selectQuizOption(${msgIdx}, ${qi}, ${oi})">
                    <strong>${letters[oi] || oi + 1}.</strong>
                    <span>${escHtml(opt)}</span>
                </button>
            `;
        }).join('');

        const expHtml = submitted ? `
            <div class="quiz-exp">
                <strong>${chosen === q.correct_index ? '✓ Correct' : '✕ Answer: ' + letters[q.correct_index]}</strong> — ${escHtml(q.explanation || '')}
                ${q.source_title ? `<div style="margin-top:4px;"><a href="/reader/?open=${encodeURIComponent(q.source_doc_id || '')}" target="_blank" style="color:var(--accent-text);font-size:0.74rem;text-decoration:none;">Source: ${escHtml(q.source_title)} ↗</a></div>` : ''}
            </div>
        ` : '';

        return `
            <div class="quiz-q">
                <div class="quiz-q-title">${qi + 1}. ${escHtml(q.question)}</div>
                <div class="quiz-opts">${optsHtml}</div>
                ${expHtml}
            </div>
        `;
    }).join('');

    const footerHtml = submitted
        ? `<div class="quiz-actions">
                <span class="quiz-score-pill">Score: ${qz.score} / ${qz.total} (${Math.round((qz.score / Math.max(1, qz.total)) * 100)}%)</span>
                <button type="button" class="tool-pill active" onclick="explainMissedQuiz(${msgIdx})">🧠 Explain Weak Areas</button>
           </div>`
        : `<div class="quiz-actions">
                <button type="button" class="btn-primary-calm" onclick="submitQuizAttempt(${msgIdx})">Check Answers</button>
                <span style="font-size:0.75rem;color:var(--text-dim);">Select all 5 answers to grade</span>
           </div>`;

    return `
        <div class="msg-row assistant">
            <div class="assistant-wrap quiz-card">
                <div class="quiz-banner">
                    <h3>⚡ ${escHtml(qz.quiz_title || '5-Question Quiz')}</h3>
                    <span style="font-size:0.74rem;color:var(--text-dim);">${escHtml(qz.course_label || '')}</span>
                </div>
                ${qsHtml}
                ${footerHtml}
            </div>
        </div>
    `;
}

function openPicLightbox(msgIdx, picIdx) {
    const msg = state.activeMessages[msgIdx];
    const im = msg?.images?.[picIdx];
    if (!im) return;
    document.getElementById('lbTitle').textContent = im.title || 'Visual Reference';
    document.getElementById('lbCaption').textContent = (im.badge ? im.badge + ' • ' : '') + (im.caption || '');
    document.getElementById('lbImage').src = im.url;
    const link = document.getElementById('lbOpenLink');
    if (im.open_url) {
        link.href = im.open_url;
        link.style.display = 'inline-flex';
    } else {
        link.style.display = 'none';
    }
    document.getElementById('picLightbox').classList.add('open');
}

function closePicLightbox() {
    document.getElementById('picLightbox').classList.remove('open');
}

async function fetchPicsForMessage(msgIdx, forcedMode = null) {
    const msg = state.activeMessages[msgIdx];
    if (!msg || msg._picsLoading) return;
    const mode = forcedMode || state.picMode;
    if (mode === 'off') return;

    // Find preceding user prompt
    let userPrompt = '';
    for (let i = msgIdx - 1; i >= 0; i--) {
        if (state.activeMessages[i]?.role === 'user') {
            userPrompt = state.activeMessages[i].content || '';
            break;
        }
    }
    if (!userPrompt) return;

    msg._picsLoading = true;
    renderChatWorkspace();
    try {
        const res = await apiPost('pic_get', {
            prompt: userPrompt,
            course_filter: state.courseFilter,
            citations: msg.citations || [],
            mode,
            message_id: msg.id || 0,
        });
        msg._picsLoading = false;
        if (res && res.ok && Array.isArray(res.images)) {
            msg.images = res.images;
        }
    } catch (_) {
        msg._picsLoading = false;
    }
    renderChatWorkspace();
}

function selectQuizOption(msgIdx, qIdx, optIdx) {
    const msg = state.activeMessages[msgIdx];
    if (!msg || !msg.quiz || msg.quiz.submitted) return;
    if (!Array.isArray(msg.quiz.user_answers)) msg.quiz.user_answers = [];
    msg.quiz.user_answers[qIdx] = optIdx;
    renderChatWorkspace();
}

async function submitQuizAttempt(msgIdx) {
    const msg = state.activeMessages[msgIdx];
    if (!msg || !msg.quiz) return;
    const answers = msg.quiz.questions.map((_, i) =>
        msg.quiz.user_answers && msg.quiz.user_answers[i] !== undefined ? msg.quiz.user_answers[i] : -1
    );
    const res = await apiPost('submit_quiz', {
        attempt_id: msg.quiz.attempt_id,
        answers,
    });
    if (!res.ok) {
        alert(res.error || 'Could not grade quiz.');
        return;
    }
    msg.quiz.submitted = true;
    msg.quiz.score = res.score;
    msg.quiz.total = res.total;
    msg.quiz.user_answers = res.user_answers;
    renderChatWorkspace();
    const sessRes = await apiGet('sessions');
    if (sessRes.ok) {
        state.sessions = sessRes.sessions || [];
        renderSessionsList();
    }
}

function explainMissedQuiz(msgIdx) {
    const msg = state.activeMessages[msgIdx];
    if (!msg || !msg.quiz) return;
    const missed = (msg.quiz.questions || []).filter((q, i) => (msg.quiz.user_answers?.[i] ?? -1) !== q.correct_index);
    const targets = missed.length ? missed : msg.quiz.questions;
    const summary = targets.map(q => `- ${q.question} (Correct: ${q.options[q.correct_index]})`).join('\n');
    const prompt = missed.length
        ? `Explain the concepts behind the ${missed.length} question(s) I missed in the quiz using my course docs:\n${summary}`
        : `Give me deeper exam-level insight on these 5 quiz topics from my course docs:\n${summary}`;
    useStarterPrompt(prompt);
}

function useStarterPrompt(text) {
    const inp = document.getElementById('promptInput');
    inp.value = text;
    autoResizePrompt();
    sendChatPrompt();
}

function setBusy(busy) {
    state.isStreaming = busy;
    document.getElementById('sendBtn').disabled = busy;
    document.getElementById('quickQuizBtn').disabled = busy;
}

async function sendChatPrompt() {
    if (state.isStreaming) return;
    const inp = document.getElementById('promptInput');
    const prompt = inp.value.trim();
    if (!prompt) return;

    inp.value = '';
    autoResizePrompt();
    setBusy(true);

    state.activeMessages.push({ role: 'user', msg_type: 'chat', content: prompt });
    const streamMsg = {
        role: 'assistant',
        msg_type: 'chat',
        content: '',
        citations: [],
        images: [],
        _picsLoading: false,
        retrieved_schema: null,
        model: state.model,
        latency_ms: 0,
    };
    state.activeMessages.push(streamMsg);
    const streamMsgIdx = state.activeMessages.length - 1;
    renderChatWorkspace();

    const chatEl = document.getElementById('chatScroll');
    const getLastMdBody = () => {
        const bodies = chatEl.querySelectorAll('.assistant-wrap .md-body');
        return bodies[bodies.length - 1] || null;
    };

    try {
        const response = await fetch('/mread/api.php?action=stream_chat', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                session_id: state.activeSessionId || '',
                course_filter: state.courseFilter,
                pinned_doc_ids: state.pinnedDocIds,
                model: state.model,
                prompt,
            }),
        });

        const reader = response.body.getReader();
        const decoder = new TextDecoder('utf-8');
        let buffer = '';

        while (true) {
            const { value, done } = await reader.read();
            if (done) break;
            buffer += decoder.decode(value, { stream: true });
            const lines = buffer.split('\n');
            buffer = lines.pop() || '';

            for (const line of lines) {
                const trimmed = line.trim();
                if (!trimmed.startsWith('data: ')) continue;
                let ev = null;
                try { ev = JSON.parse(trimmed.slice(6)); } catch (_) { continue; }
                if (!ev) continue;

                if (ev.type === 'meta') {
                    if (ev.session?.id) state.activeSessionId = ev.session.id;
                    streamMsg.citations = ev.citations || [];
                    streamMsg.retrieved_schema = ev.schema || null;
                    streamMsg.model = ev.model || state.model;
                } else if (ev.type === 'delta') {
                    streamMsg.content += (ev.text || '');
                    const target = getLastMdBody();
                    if (target) {
                        target.innerHTML = renderMarkdownSafe(streamMsg.content);
                        chatEl.scrollTop = chatEl.scrollHeight;
                    }
                } else if (ev.type === 'error') {
                    streamMsg.content += `\n\n> Error: ${ev.error || 'Request failed'}`;
                    renderChatWorkspace();
                } else if (ev.type === 'done') {
                    streamMsg.id = ev.message_id || null;
                    streamMsg.latency_ms = ev.latency_ms || 0;
                    if (ev.model) streamMsg.model = ev.model;
                    if (ev.sessions) {
                        state.sessions = ev.sessions;
                        renderSessionsList();
                    }
                    document.getElementById('latencyBadge').textContent = `${streamMsg.latency_ms}ms`;
                    renderChatWorkspace();

                    // Trigger Hybrid Pic Get asynchronously so text streaming had 0ms delay!
                    if (state.picMode !== 'off') {
                        fetchPicsForMessage(streamMsgIdx, state.picMode);
                    }
                }
            }
        }
    } catch (err) {
        streamMsg.content = `> Network error communicating with Cannai endpoint: ${err.message}`;
        renderChatWorkspace();
    } finally {
        setBusy(false);
    }
}

async function generateQuickQuiz() {
    if (state.isStreaming) return;
    const inp = document.getElementById('promptInput');
    const topic = inp.value.trim();
    if (topic) inp.value = '';
    autoResizePrompt();
    setBusy(true);

    const chatEl = document.getElementById('chatScroll');
    state.activeMessages.push({
        role: 'assistant',
        msg_type: 'chat',
        content: `Generating 5-question grounded quiz for **${getActiveCourseMeta().course}**…`,
        model: state.model,
    });
    renderChatWorkspace();

    try {
        const res = await apiPost('quiz', {
            session_id: state.activeSessionId || '',
            course_filter: state.courseFilter,
            pinned_doc_ids: state.pinnedDocIds,
            model: state.model,
            topic,
        });
        state.activeMessages.pop();
        if (!res.ok) {
            state.activeMessages.push({
                role: 'assistant',
                msg_type: 'chat',
                content: `> Quiz Error: ${res.error || 'Could not generate quiz'}`,
                model: state.model,
            });
        } else {
            if (res.session?.id) state.activeSessionId = res.session.id;
            await openSession(state.activeSessionId);
            if (res.sessions) {
                state.sessions = res.sessions;
                renderSessionsList();
            }
            document.getElementById('latencyBadge').textContent = `Quiz ${res.latency_ms || 0}ms`;
            return;
        }
    } catch (err) {
        state.activeMessages.pop();
        state.activeMessages.push({
            role: 'assistant',
            msg_type: 'chat',
            content: `> Error generating quiz: ${err.message}`,
            model: state.model,
        });
    } finally {
        setBusy(false);
        renderChatWorkspace();
        chatEl.scrollTop = chatEl.scrollHeight;
    }
}

async function triggerReindex() {
    const lbl = document.getElementById('reindexLabel');
    lbl.textContent = 'Syncing…';
    try {
        const res = await apiPost('reindex', { force: false });
        if (res.ok) {
            state.catalogSummary = res.catalog_summary || {};
            state.courses = res.courses || [];
            populateSelectors();
            document.getElementById('courseSelect').value = state.courseFilter;
            document.getElementById('syncNotifDot').classList.remove('show');
            lbl.textContent = `Synced (${res.index_result?.total_docs || 0})`;
            await loadCourseDocs();
        } else {
            lbl.textContent = 'Sync Failed';
        }
    } catch (_) {
        lbl.textContent = 'Sync Failed';
    }
}

async function openCourseJsonModal() {
    const res = await apiGet('course_json', { course: state.courseFilter });
    if (!res.ok) return;
    document.getElementById('jsonModalTitle').textContent = `Course JSON • ${res.file}`;
    document.getElementById('jsonModalSub').textContent = 'Structured JSON schema grounded into Groq prompts & quizzes';
    document.getElementById('jsonModalPre').textContent = JSON.stringify(res.json, null, 2);
    document.getElementById('jsonModal').classList.add('open');
}

function openExamRadarModal() {
    const meta = getActiveCourseMeta();
    const payload = {
        course: meta.course,
        exam_radar_active: Boolean(meta.exam_radar_active),
        exam_intel_docs_indexed: meta.exam_radar_docs || [],
        active_lecturer_directives: meta.exam_radar_directives || [],
    };
    document.getElementById('jsonModalTitle').textContent = `🎯 Exam Radar • ${meta.course}`;
    document.getElementById('jsonModalSub').textContent = 'Lecturer exam tips & past tests automatically steering answers';
    document.getElementById('jsonModalPre').textContent = JSON.stringify(payload, null, 2);
    document.getElementById('jsonModal').classList.add('open');
}

function inspectMessageSchema(schemaKey) {
    const sc = state.msgSchemas[schemaKey];
    if (!sc) return;
    document.getElementById('jsonModalTitle').textContent = 'Retrieved Grounding Context';
    document.getElementById('jsonModalSub').textContent = `${sc.course_scope || ''} • ${sc.retrieved_chunks_count || 0} chunks`;
    document.getElementById('jsonModalPre').textContent = JSON.stringify(sc, null, 2);
    document.getElementById('jsonModal').classList.add('open');
}

function closeJsonModal() {
    document.getElementById('jsonModal').classList.remove('open');
}

function toggleRightDrawer(explicit) {
    state.rightOpen = explicit !== undefined ? !!explicit : !state.rightOpen;
    document.getElementById('rightDrawer').classList.toggle('open', state.rightOpen);
    document.getElementById('drawerBackdrop').classList.toggle('open', state.rightOpen);
    document.getElementById('docsToggleBtn').classList.toggle('active', state.rightOpen);
}

function toggleLeftSidebar() {
    const shell = document.getElementById('studioShell');
    if (window.innerWidth <= 860) {
        shell.classList.toggle('left-open-mobile');
        return;
    }
    state.leftCollapsed = !state.leftCollapsed;
    shell.classList.toggle('left-collapsed', state.leftCollapsed);
}

function exportActiveSessionMarkdown() {
    if (!state.activeMessages.length) return;
    const sess = state.sessions.find(s => s.id === state.activeSessionId);
    const title = sess?.title || 'Cannai mRead Session';
    const md = [`# ${title}`, `Course: ${getActiveCourseMeta().course}`, ''];
    for (const m of state.activeMessages) {
        md.push(m.role === 'user' ? `## You\n${m.content}\n` : `## Cannai (mRead)\n${m.content}\n`);
    }
    const blob = new Blob([md.join('\n')], { type: 'text/markdown' });
    const a = document.createElement('a');
    a.href = URL.createObjectURL(blob);
    a.download = `${title.replace(/[^a-z0-9]+/gi, '_').toLowerCase()}.md`;
    a.click();
}

function autoResizePrompt() {
    const inp = document.getElementById('promptInput');
    inp.style.height = 'auto';
    inp.style.height = Math.min(170, inp.scrollHeight) + 'px';
}

document.getElementById('promptInput').addEventListener('input', autoResizePrompt);
document.getElementById('promptInput').addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        sendChatPrompt();
    }
});

bootstrapMRead();
</script>
<script src="/gateway_qr_modal.js?v=<?= @filemtime('/var/www/html/gateway_qr_modal.js') ?: 1 ?>"></script>
</body>
</html>
