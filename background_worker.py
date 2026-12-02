"""Start a Windows worker without inheriting the PHP request's console or pipes."""

import subprocess
import sys


if __name__ == "__main__":
    log_path, *command = sys.argv[1:]
    with open(log_path, "ab") as log:
        subprocess.Popen(
            command,
            stdin=subprocess.DEVNULL,
            stdout=log,
            stderr=subprocess.STDOUT,
            close_fds=True,
            creationflags=subprocess.DETACHED_PROCESS | subprocess.CREATE_NEW_PROCESS_GROUP,
        )
