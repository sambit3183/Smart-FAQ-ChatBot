<style>
    :root {
      color-scheme: light;
      font-family: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
      color: #1F3347;
      background: #FFE7EA;
    }

    * {
      box-sizing: border-box;
    }

    body {
      min-height: 100vh;
      margin: 0;
      background:
        radial-gradient(ellipse at 12% 10%, rgba(255, 255, 255, 0.8), transparent 38%),
        #FFE7EA;
    }

    header {
      border-bottom: 1px solid #F4D9B6;
      background: #FFFFFF;
      box-shadow: 0 4px 18px rgba(31, 51, 71, 0.05);
    }

    header nav {
      display: flex;
      width: min(1200px, calc(100% - 40px));
      min-height: 68px;
      margin: 0 auto;
      align-items: center;
      gap: 16px;
    }

    header nav a {
      color: #245F94;
      font-size: 0.9rem;
      font-weight: 600;
      text-decoration: none;
    }

    header nav a:first-child {
      margin-right: auto;
      padding: 9px 14px;
      border: 1px solid #4898DF;
      border-radius: 9px;
      background: #5BAFF9;
      color: #1F3347;
    }

    header nav a:hover {
      color: #163F65;
      text-decoration: underline;
    }

    header nav a:first-child:hover {
      background: #78BEFA;
      color: #1F3347;
      text-decoration: none;
    }

    main {
      width: min(980px, calc(100% - 40px));
      margin: 40px auto;
    }

    h1 {
      margin: 0 0 24px;
      font-size: clamp(1.7rem, 4vw, 2.2rem);
      line-height: 1.2;
    }

    section {
      margin-bottom: 22px;
      padding: 24px;
      border: 1px solid #F4D9B6;
      border-radius: 16px;
      background: #FFFFFF;
      box-shadow: 0 8px 24px rgba(31, 51, 71, 0.06);
    }

    h2 {
      margin: 0 0 18px;
      font-size: 1.25rem;
    }

    dl {
      display: grid;
      grid-template-columns: max-content minmax(0, 1fr);
      gap: 12px 20px;
      margin: 0 0 20px;
    }

    dt {
      color: #657789;
      font-size: 0.9rem;
      font-weight: 600;
    }

    dd {
      min-width: 0;
      margin: 0;
      overflow-wrap: anywhere;
      font-weight: 600;
    }

    #ticket-status,
    #conversation-status,
    #assigned-agent {
      display: inline-block;
      padding: 4px 10px;
      border: 1px solid #D3DCE4;
      border-radius: 999px;
      background: #F7FAFC;
      font-size: 0.85rem;
    }

    section[aria-label="Ticket details"] form {
      display: inline-flex;
      flex-wrap: wrap;
      align-items: center;
      gap: 8px;
      margin: 4px 12px 0 0;
    }

    label {
      font-size: 0.9rem;
      font-weight: 600;
    }

    select,
    textarea {
      min-height: 42px;
      padding: 8px 11px;
      border: 1px solid #D3DCE4;
      border-radius: 9px;
      background: #FFFFFF;
      color: #1F3347;
      font: inherit;
    }

    select:focus,
    textarea:focus {
      border-color: #5BAFF9;
      outline: none;
      box-shadow: 0 0 0 3px rgba(91, 175, 249, 0.2);
    }

    button {
      min-height: 42px;
      padding: 8px 18px;
      border: 1px solid #4898DF;
      border-radius: 9px;
      background: #5BAFF9;
      color: #1F3347;
      font: inherit;
      font-weight: 700;
      cursor: pointer;
    }

    button:hover {
      background: #78BEFA;
    }

    button:focus-visible,
    a:focus-visible,
    select:focus-visible,
    textarea:focus-visible {
      outline: 3px solid rgba(36, 95, 148, 0.35);
      outline-offset: 2px;
    }

    #message-list {
      display: grid;
      max-height: 60vh;
      margin: 0;
      padding: 0 4px 0 0;
      gap: 10px;
      overflow-y: auto;
      list-style: none;
    }

    #message-list li {
      padding: 12px 14px;
      border: 1px solid #F4D9B6;
      border-radius: 12px;
      background: #FFFAF8;
      line-height: 1.55;
      overflow-wrap: anywhere;
    }

    #message-list strong {
      display: inline-block;
      min-width: 54px;
      color: #245F94;
      text-transform: capitalize;
    }

    #message-list span:first-of-type {
      color: #738395;
      font-size: 0.82rem;
    }

    #message-list span:last-of-type {
      display: block;
      margin-top: 4px;
      white-space: pre-wrap;
    }

    section[aria-label="Conversation transcript"] > form {
      display: grid;
      gap: 10px;
      margin-top: 20px;
    }

    #reply-body {
      width: 100%;
      min-height: 120px;
      resize: vertical;
    }

    [role="alert"] {
      margin: 0 0 20px;
      padding: 12px 14px;
      border: 1px solid #E8A6A6;
      border-radius: 10px;
      background: #FFF1F1;
      color: #8A2929;
    }

    @media (max-width: 600px) {
      header nav {
        width: calc(100% - 32px);
        min-height: 60px;
        flex-wrap: wrap;
        gap: 12px 16px;
        padding: 12px 0;
      }

      header nav a:first-child {
        width: 100%;
        margin-right: 0;
      }

      main {
        width: calc(100% - 32px);
        margin: 26px auto;
      }

      section {
        padding: 18px;
      }

      dl {
        grid-template-columns: minmax(0, 1fr);
        gap: 6px;
      }

      dd {
        margin-bottom: 8px;
      }

      section[aria-label="Ticket details"] form {
        display: flex;
        margin-right: 0;
      }
    }
  </style>
  </head>
