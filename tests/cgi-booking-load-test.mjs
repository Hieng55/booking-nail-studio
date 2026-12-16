import { spawn } from 'node:child_process';
import { readFile } from 'node:fs/promises';
import path from 'node:path';

const [phpCgi, extensionDir, runtime, totalArg = '30', ipMode = 'same'] = process.argv.slice(2);
if (!phpCgi || !extensionDir || !runtime) throw new Error('Usage: node cgi-booking-load-test.mjs <php-cgi> <extension-dir> <runtime> [requests]');
const total = Number(totalArg);
const services = JSON.parse(await readFile(path.join(runtime, 'data', 'services.json'), 'utf8'));
if (!services.length) throw new Error('No services available.');
const date = new Date();
date.setDate(date.getDate() + 7);
const appointmentDate = [date.getFullYear(), String(date.getMonth() + 1).padStart(2, '0'), String(date.getDate()).padStart(2, '0')].join('-');

function request(index) {
  const body = JSON.stringify({ action: 'create_booking', name: `CGI Load Guest ${index}`, phone: `(401) 888-${String(index).padStart(4, '0')}`, email: '', note: 'local CGI concurrency test', date: appointmentDate, time: '10:00', serviceIds: [services[0].id] });
  const environment = {
    ...process.env,
    REDIRECT_STATUS: '1', GATEWAY_INTERFACE: 'CGI/1.1', SERVER_PROTOCOL: 'HTTP/1.1', REQUEST_METHOD: 'POST',
    SCRIPT_FILENAME: path.join(runtime, 'api.php'), SCRIPT_NAME: '/api.php', REQUEST_URI: '/api.php', DOCUMENT_ROOT: runtime,
    REMOTE_ADDR: ipMode === 'unique' ? `10.20.0.${index}` : '127.0.0.1', SERVER_NAME: 'localhost', SERVER_PORT: '80', CONTENT_TYPE: 'application/json', CONTENT_LENGTH: String(Buffer.byteLength(body))
  };
  return new Promise((resolve, reject) => {
    const child = spawn(phpCgi, ['-d', `extension_dir=${extensionDir}`, '-d', 'extension=mbstring', '-d', 'extension=pdo_mysql', '-d', 'display_errors=0'], { env: environment });
    let stdout = '', stderr = '';
    child.stdout.on('data', chunk => { stdout += chunk; });
    child.stderr.on('data', chunk => { stderr += chunk; });
    child.on('error', reject);
    child.on('close', exit => {
      const separator = stdout.includes('\r\n\r\n') ? '\r\n\r\n' : '\n\n';
      const [headers = '', payload = ''] = stdout.split(separator, 2);
      const statusMatch = headers.match(/^Status:\s+(\d+)/mi);
      const status = statusMatch ? Number(statusMatch[1]) : 200;
      let data = {}; try { data = JSON.parse(payload); } catch {}
      resolve({ exit, status, data, stderr });
    });
    child.stdin.end(body);
  });
}

const started = performance.now();
const responses = await Promise.all(Array.from({ length: total }, (_, index) => request(index + 1)));
const counts = responses.reduce((all, response) => { all[response.status] = (all[response.status] || 0) + 1; return all; }, {});
const codes = responses.map(response => response.data.booking?.code).filter(Boolean);
const processFailures = responses.filter(response => response.exit !== 0 || response.stderr).map(response => ({ exit: response.exit, stderr: response.stderr.trim() }));
console.log(JSON.stringify({ requests: total, ipMode, milliseconds: Math.round(performance.now() - started), statuses: counts, successfulCodes: codes.length, uniqueSuccessfulCodes: new Set(codes).size, processFailures: processFailures.slice(0, 3), sampleErrors: [...new Set(responses.map(response => response.data.message).filter(Boolean))].slice(0, 3) }, null, 2));
