"""Local development watcher. Restarts only its own PHP process when demo files change."""
from pathlib import Path
import subprocess,time,os,msvcrt
import certifi
root=Path(__file__).parent;private=root/'private';private.mkdir(exist_ok=True)
guard=open(private/'watch.lock','a+b');guard.seek(0);guard.write(b'1');guard.flush();guard.seek(0)
try:msvcrt.locking(guard.fileno(),msvcrt.LK_NBLCK,1)
except OSError:raise SystemExit('Demo watcher already running.')
(private/'watch.pid').write_text(str(os.getpid()),encoding='ascii')
php=Path('C:/LChat/community-qa/php/php.exe')
args=[str(php),'-n','-d','extension_dir='+str(php.parent/'ext'),'-d','extension=curl','-d','curl.cainfo='+certifi.where(),'-S','127.0.0.1:18566','-t',str(root/'public')]
def signature():return tuple((str(p),p.stat().st_mtime_ns,p.stat().st_size)for p in sorted((root/'public').rglob('*'))if p.is_file()and p.suffix in ['.php','.html','.js','.css'])
def stop(child):
 if child and child.poll()is None:
  child.terminate()
  try:child.wait(timeout=5)
  except subprocess.TimeoutExpired:child.kill();child.wait()
child=None
with open(private/'php-demo.log','ab',buffering=0)as log:
 try:
  last=None
  while True:
   current=signature()
   if current!=last or child is None or child.poll()is not None:
    stop(child);child=subprocess.Popen(args,stdin=subprocess.DEVNULL,stdout=log,stderr=log,creationflags=subprocess.CREATE_NO_WINDOW);last=current
   time.sleep(2)
 finally:stop(child)
