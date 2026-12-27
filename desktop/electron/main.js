// The app's entry point, in place of NativePHP's src/main/index.js: the same start-up,
// with a splash screen that says what it is doing, and only one LineLedger at a time.
// build.sh copies it in; patch.php makes NativePHP report the steps.
import NativePHP from '#plugin';
import { app, BrowserWindow, nativeTheme } from 'electron';
import path from 'path';
import fixPath from 'fix-path';

fixPath();

const buildPath = path.resolve(import.meta.dirname, import.meta.env.MAIN_VITE_NATIVEPHP_BUILD_PATH);
const appPath = path.join(buildPath, 'app');
const php = path.join(buildPath, 'php', process.platform === 'win32' ? 'php.exe' : 'php');

let splash = null;
let step = 'start';
let quitAfterBooks = false;

function tell(name) {
    step = name;
    splash?.webContents.executeJavaScript(`show(${JSON.stringify(name)})`).catch(() => {});
}

function openSplash() {
    splash = new BrowserWindow({
        width: 420,
        height: 300,
        frame: false,
        resizable: false,
        maximizable: false,
        fullscreenable: false,
        title: 'LineLedger',
        icon: path.join(buildPath, 'icon.png'),
        backgroundColor: nativeTheme.shouldUseDarkColors ? '#10202b' : '#fafdfe',
    });
    splash.on('closed', () => (splash = null));
    splash.webContents.on('did-finish-load', () => tell(step));
    splash.loadFile(path.join(appPath, 'desktop', 'electron', 'splash.html'), { query: { lang: app.getLocale() } });
}

// A second click on the icon shows the LineLedger that is already starting or open. Two
// would write to, or upgrade, the same books at once.
if (!app.requestSingleInstanceLock()) {
    app.exit(0);
} else {
    app.on('second-instance', () => {
        const window = BrowserWindow.getAllWindows().find((w) => w !== splash) ?? splash;
        if (window?.isMinimized()) window.restore();
        window?.show();
        window?.focus();
    });

    app.on('lineledger:step', (name) => {
        if (quitAfterBooks && name === 'open') {
            app.exit(0);
        }
        tell(name);
    });

    // Quitting halfway through an upgrade would leave it running with nobody watching.
    app.on('before-quit', (event) => {
        if (step === 'books' || step === 'upgrade') {
            event.preventDefault();
            quitAfterBooks = true;
        }
    });

    app.on('browser-window-created', (_, window) => {
        if (splash && window !== splash) {
            window.once('show', () => splash?.close());
        }
    });

    process.on('unhandledRejection', (error) => {
        console.error(error);
        if (splash) tell('failed');
    });

    app.whenReady().then(() => {
        openSplash();
        NativePHP.bootstrap(app, path.join(buildPath, 'icon.png'), php, path.join(buildPath, 'cacert.pem'), appPath);
    });
}
