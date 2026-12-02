"""Run the local, signed-in ChatGPT CLI for Blog Maker."""

import json
import os
from pathlib import Path
import shutil
import sys

from agent_runner import AgentError, CodexAgent


def main(request):
    executable = request.get("codex") or shutil.which("codex.exe" if os.name == "nt" else "codex")
    if not executable and os.name == "nt":
        npm = Path.home() / ".local" / "bin" / "node_modules" / "@openai" / "codex" / "node_modules" / "@openai"
        executable = next(npm.glob("codex-win32-*/vendor/*/bin/codex.exe"), None)
    codex = CodexAgent(executable)
    for key in tuple(codex.env):
        if key.upper() in {
            "OPENAI_API_KEY", "OPENAI_BASE_URL", "CODEX_API_KEY", "CODEX_ACCESS_TOKEN",
        }:
            del codex.env[key]
    codex.env["BLOG_MAKER_WEB_SEARCH"] = "disabled"

    status = codex.status()
    if request["action"] == "status":
        return {"installed": bool(executable), "ready": status["ready"]}
    if request["action"] != "generate":
        raise RuntimeError("Unknown ChatGPT CLI action.")
    if not executable:
        raise RuntimeError("Install Codex CLI or set BLOG_CODEX_CLI on the Blog Maker server.")
    if not status["ready"]:
        raise RuntimeError("Sign in with codex login on the Blog Maker server and try again.")
    prompt = "Write only from the editorial prompt below. Do not use tools or read local files. Return only the requested JSON.\n\n"
    try:
        return {"draft": codex.generate(prompt + request["prompt"])}
    except AgentError as error:
        raise RuntimeError("ChatGPT CLI could not generate a draft. Check your Codex session and usage limits.") from error


if __name__ == "__main__":
    try:
        response = main(json.load(sys.stdin.buffer))
    except RuntimeError as error:
        response = {"error": str(error)}
    except (OSError, ValueError, KeyError):
        response = {"error": "Blog Maker could not run the ChatGPT CLI."}
    sys.stdout.write(json.dumps(response, ensure_ascii=True))
