"""Small adapter that lets Blog Maker use the installed Codex and Antigravity CLIs."""

import os
import json
from pathlib import Path
import subprocess
import tempfile


class AgentError(RuntimeError):
    pass


def _home_environment():
    env = os.environ.copy()
    home = env.get("USERPROFILE") or env.get("HOME")
    if home:
        env.setdefault("HOME", home)
        env.setdefault("CODEX_HOME", str(Path(home) / ".codex"))
    return env


class _Provider:
    def __init__(self, executable):
        self.executable = str(executable) if executable else None
        self.env = _home_environment()

    def _login_window(self, args):
        if not self.executable:
            raise AgentError("The CLI is not installed.")
        if os.name != "nt":
            raise AgentError("Open a terminal and run the CLI login command.")
        try:
            import ctypes

            shell_execute = ctypes.windll.shell32.ShellExecuteW
            shell_execute.restype = ctypes.c_void_p
            command_processor = self.env.get(
                "COMSPEC",
                str(Path(os.environ.get("WINDIR", r"C:\Windows")) / "System32" / "cmd.exe"),
            )
            command = subprocess.list2cmdline([self.executable, *args])
            parameters = subprocess.list2cmdline(["/k", command])
            result = shell_execute(
                None, "open", command_processor, parameters,
                tempfile.gettempdir(), 1,  # SW_SHOWNORMAL: show the interactive CLI window
            )
            if not result or int(result) <= 32:
                raise OSError(f"Windows could not open the CLI (ShellExecute result {int(result or 0)}).")
        except OSError as exc:
            raise AgentError(f"Could not open the CLI sign-in window: {exc}") from None


class CodexAgent(_Provider):
    def status(self):
        if not self.executable:
            return {"ready": False, "message": "Codex CLI is not installed."}
        try:
            result = subprocess.run(
                [self.executable, "login", "status"],
                cwd=tempfile.gettempdir(), env=self.env,
                capture_output=True, text=True, timeout=20,
                creationflags=subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0,
            )
        except (OSError, subprocess.TimeoutExpired) as exc:
            return {"ready": False, "message": f"Could not check Codex sign-in: {exc}"}
        message = (result.stdout or result.stderr).strip()
        ready = result.returncode == 0 and "logged in" in message.lower()
        if ready:
            message = next((line.strip() for line in message.splitlines() if "logged in" in line.lower()), "Connected.")
        return {
            "ready": ready,
            "message": message if message else ("Sign in with Codex." if not ready else "Connected."),
        }

    def start_login(self):
        self._login_window(["login"])

    def generate(self, prompt):
        if not self.executable:
            raise AgentError("Codex CLI is not installed.")
        output_path = None
        try:
            with tempfile.NamedTemporaryFile(prefix="blog-maker-codex-", suffix=".txt", delete=False) as output:
                output_path = output.name
            web_search = self.env.get("BLOG_MAKER_WEB_SEARCH", self.env.get("PAGEWATCH_BLOG_WEB_SEARCH", "live"))
            command = [
                self.executable, "exec", "--skip-git-repo-check", "--ephemeral",
                "--sandbox", "read-only", "-c", f'web_search="{web_search}"',
                "-c", 'model_reasoning_effort="low"',
                "--output-last-message", output_path, "-",
            ]
            result = subprocess.run(
                command, input=prompt, cwd=tempfile.gettempdir(), env=self.env,
                capture_output=True, encoding="utf-8", errors="replace", timeout=900,
                creationflags=subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0,
            )
            if result.returncode != 0:
                detail = (result.stderr or result.stdout).strip()
                raise AgentError(detail[-1500:] or "Codex CLI could not generate a draft.")
            try:
                draft = Path(output_path).read_text(encoding="utf-8").strip()
            except OSError:
                draft = ""
            if not draft:
                raise AgentError("Codex CLI returned an empty draft.")
            return draft
        except subprocess.TimeoutExpired:
            raise AgentError("Codex CLI took too long to generate the draft.") from None
        except OSError as exc:
            raise AgentError(f"Could not run Codex CLI: {exc}") from None
        finally:
            if output_path:
                try:
                    os.remove(output_path)
                except OSError:
                    pass


class AntigravityAgent(_Provider):
    def status(self):
        if not self.executable:
            return {"ready": False, "message": "Antigravity CLI is not installed."}
        try:
            result = subprocess.run(
                [self.executable, "models"],
                cwd=tempfile.gettempdir(), env=self.env,
                capture_output=True, text=True, timeout=30,
                creationflags=subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0,
            )
        except subprocess.TimeoutExpired:
            return {"ready": False, "message": "Antigravity sign-in check timed out."}
        except OSError as exc:
            return {"ready": False, "message": f"Could not check Antigravity sign-in: {exc}"}
        if result.returncode == 0:
            return {"ready": True, "message": "Connected to Antigravity."}
        output = (result.stdout or "") + "\n" + (result.stderr or "")
        lines = [line.strip() for line in output.splitlines() if line.strip()]
        useful = next((line for line in reversed(lines) if line.startswith(("Error:", "ERROR:"))), "")
        if not useful:
            useful = next((line for line in reversed(lines) if "access is denied" in line.lower() or "not logged in" in line.lower()), "")
        return {"ready": False, "message": useful or "Antigravity is not signed in. Click Connect to sign in."}

    def start_login(self):
        self._login_window([])

    def generate(self, prompt):
        if not self.executable:
            raise AgentError("Antigravity CLI is not installed.")
        if len(prompt.encode("utf-16-le")) // 2 > 28000:
            raise AgentError("This prompt is too large for the Antigravity CLI command line. Use the connected Codex CLI instead.")
        try:
            result = subprocess.run(
                [self.executable, "--output-format=json", "--print=" + prompt],
                cwd=tempfile.gettempdir(), env=self.env,
                capture_output=True, text=True, timeout=900,
                creationflags=subprocess.CREATE_NO_WINDOW if os.name == "nt" else 0,
            )
        except subprocess.TimeoutExpired:
            raise AgentError("Antigravity CLI took too long to generate the draft.") from None
        except OSError as exc:
            raise AgentError(f"Could not run Antigravity CLI: {exc}") from None
        if result.returncode != 0:
            detail = (result.stderr or result.stdout).strip()
            raise AgentError(detail[-1500:] or "Antigravity CLI could not generate a draft.")
        try:
            envelope = json.loads(result.stdout)
        except (ValueError, TypeError):
            envelope = None
        if isinstance(envelope, dict):
            if envelope.get("status") != "SUCCESS":
                raise AgentError(str(envelope.get("error") or "Antigravity CLI did not complete the request."))
            response = envelope.get("response", "").strip()
        else:
            response = result.stdout.strip()
        if not response:
            raise AgentError("Antigravity CLI returned an empty draft.")
        return response


class WritingAgents:
    def __init__(self, codex, antigravity):
        self.providers = {"codex": codex, "antigravity": antigravity}
        self.names = {"codex": "ChatGPT (Codex CLI)", "antigravity": "Google Antigravity CLI"}

    def status(self, name):
        return self.providers[name].status()

    def start_login(self, name):
        self.providers[name].start_login()

    def generate(self, prompt):
        errors = []
        for name in ("codex", "antigravity"):
            provider = self.providers[name]
            if not provider.executable:
                continue
            try:
                return provider.generate(prompt), name
            except AgentError as exc:
                errors.append(f"{self.names[name]}: {exc}")
        raise AgentError(" ".join(errors) if errors else "Install Codex CLI or Antigravity CLI first.")
