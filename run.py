import os
import sys
import time
import shutil
import signal
import subprocess
import threading
from pathlib import Path
from datetime import datetime

ROOT = Path(__file__).resolve().parent

PHP = shutil.which("php")

PROCESSES = {}
PRINT_LOCK = threading.Lock()

COLORS = {
    "SERVER": "\033[96m",
    "QUEUE": "\033[92m",
    "SCHEDULER": "\033[93m",
    "SYSTEM": "\033[95m",
    "ERROR": "\033[91m",
}

RESET = "\033[0m"

COMMANDS = {
    "SERVER": [
        "artisan",
        "serve",
        "--host=127.0.0.1",
        "--port=8000",
    ],
    "QUEUE": [
        "artisan",
        "queue:work",
        "--tries=3",
        "--timeout=90",
        "--sleep=3",
    ],
    "SCHEDULER": [
        "artisan",
        "schedule:work",
    ],
}


def log(name, message):
    timestamp = datetime.now().strftime("%H:%M:%S")
    color = COLORS.get(name, RESET)

    with PRINT_LOCK:
        print(
            f"{color}[{timestamp}] [{name}]{RESET} {message}",
            flush=True,
        )


def stream_output(name, process):
    try:
        for line in process.stdout:
            log(name, line.rstrip())
    finally:
        process.stdout.close()


def start_process(name, command):
    log("SYSTEM", f"Starting {name.lower()}...")

    options = {}

    if os.name == "nt":
        options["creationflags"] = (
            subprocess.CREATE_NEW_PROCESS_GROUP
        )
    else:
        options["start_new_session"] = True

    process = subprocess.Popen(
        [PHP, *command],
        cwd=ROOT,
        stdout=subprocess.PIPE,
        stderr=subprocess.STDOUT,
        stdin=subprocess.DEVNULL,
        text=True,
        encoding="utf-8",
        errors="replace",
        bufsize=1,
        **options,
    )

    PROCESSES[name] = process

    threading.Thread(
        target=stream_output,
        args=(name, process),
        daemon=True,
    ).start()

    log("SYSTEM", f"{name} started (PID: {process.pid})")


def stop_process(name, process):
    log("SYSTEM", f"Stopping {name.lower()}...")

    try:
        if os.name == "nt":
            if process.poll() is None:
                process.send_signal(signal.CTRL_BREAK_EVENT)

                try:
                    process.wait(timeout=5)
                except subprocess.TimeoutExpired:
                    pass

            if process.poll() is None:
                subprocess.run(
                    [
                        "taskkill",
                        "/PID",
                        str(process.pid),
                        "/T",
                        "/F",
                    ],
                    stdout=subprocess.DEVNULL,
                    stderr=subprocess.DEVNULL,
                    check=False,
                )
        else:
            os.killpg(process.pid, signal.SIGTERM)

            try:
                process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                os.killpg(process.pid, signal.SIGKILL)

    except (ProcessLookupError, OSError):
        if process.poll() is None:
            process.kill()


def shutdown():
    log("SYSTEM", "Shutting down Laravel services...")

    for name, process in reversed(list(PROCESSES.items())):
        stop_process(name, process)

    log("SYSTEM", "Shutdown completed.")


def validate_environment():
    if PHP is None:
        log("ERROR", "PHP was not found in your PATH.")
        return False

    required_files = [
        ROOT / "artisan",
        ROOT / ".env",
        ROOT / "vendor" / "autoload.php",
    ]

    for file in required_files:
        if not file.exists():
            log("ERROR", f"Missing required file: {file}")
            return False

    return True


def main():
    if os.name == "nt":
        os.system("")

    print("=" * 60)
    print("        PGNO PAYROLL - DEVELOPMENT RUNNER")
    print("=" * 60)

    if not validate_environment():
        return 1

    log("SYSTEM", f"Project: {ROOT}")
    log("SYSTEM", f"PHP: {PHP}")
    log("SYSTEM", "API: http://127.0.0.1:8000/api/v1")
    log("SYSTEM", "Press CTRL+C to stop all services.")

    print("=" * 60)

    exit_code = 0

    try:
        for name, command in COMMANDS.items():
            start_process(name, command)

        while True:
            for name, process in PROCESSES.items():
                code = process.poll()

                if code is not None:
                    log(
                        "ERROR",
                        f"{name} exited with code {code}.",
                    )
                    exit_code = 1
                    return exit_code

            time.sleep(1)

    except KeyboardInterrupt:
        print()
        log("SYSTEM", "Shutdown requested.")

    except Exception as error:
        log("ERROR", str(error))
        exit_code = 1

    finally:
        shutdown()

    return exit_code


if __name__ == "__main__":
    sys.exit(main())