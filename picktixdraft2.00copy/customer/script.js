const GENRES = ["All","Action","Anime","Comedy","Drama","Horror","Romance","Sci-Fi"];
let MOVIES = [];   // loaded from the database (api.php?action=movies)
let HALLS = {};    // { "Hall 1": {rows, cols}, ... } — each hall's real seating layout
const PRICE = 300;   // display only — the server sets the real price in api.php
let MAX_SEATS = 8;   // per reservation; the server sends the real cap with the movie list (api.php MAX_SEATS)

// Loading feedback: disable a button, show a spinner (+ optional label) while a request runs, then restore it.
function setBusy(btn, busy, text){
  if(!btn) return;
  if(busy){
    btn.dataset.idle = btn.innerHTML;
    if(text) btn.textContent = text;
    btn.classList.add('is-busy');
    btn.disabled = true;
    btn.setAttribute('aria-busy', 'true');
  } else {
    if(btn.dataset.idle !== undefined){ btn.innerHTML = btn.dataset.idle; delete btn.dataset.idle; }
    btn.classList.remove('is-busy');
    btn.disabled = false;
    btn.removeAttribute('aria-busy');
  }
}

// "2026-10-24" -> "Sat, Oct 24" (short) or "Saturday, October 24, 2026" (long)
function fmtDate(iso, long){
  const [y,m,d] = iso.split('-').map(Number);
  const dt = new Date(y, m-1, d);   // local date, avoids UTC off-by-one-day issues
  return dt.toLocaleDateString('en-US', long
    ? {weekday:'long', month:'long', day:'numeric', year:'numeric'}
    : {weekday:'short', month:'short', day:'numeric'});
}

let state = { user:null, userId:null, email:'', genre:"All", query:"", movie:null, date:null, time:null, hall:null, seats:[], taken:[], authMode:"login", reservations:[], justSignedUp:false };

function posterBg(m){
  const grad = `linear-gradient(160deg, ${m.color1}, ${m.color2})`;
  return m.poster ? `background:url('${m.poster}') center/cover no-repeat, ${grad};` : `background:${grad};`;
}
function initials(t){ return t.split(" ").map(w=>w[0]).slice(0,2).join(""); }

async function api(action, {method='GET', params={}, body=null} = {}){
  const qs = new URLSearchParams({action, ...params});
  let res;
  try{
    res = await fetch('api.php?' + qs, {
      method,
      cache: 'no-store',                      // always ask the server; never reuse a cached answer
      headers: body ? {'Content-Type':'application/json'} : {},
      body: body ? JSON.stringify(body) : undefined
    });
  }catch(e){
    throw new Error('Cannot reach the server. Start Apache in XAMPP and open the site at http://localhost/picktix/');
  }
  let data;
  try{ data = await res.json(); }
  catch(e){ throw new Error('The server sent an unexpected response. Check that PHP is running and api.php is in the same folder.'); }
  if(!res.ok){ const err = new Error(data.error || 'Something went wrong.'); err.status = res.status; throw err; }
  return data;
}
function showBanner(msg){
  const el = document.getElementById('appError');
  el.textContent = msg;
  el.style.display = msg ? 'block' : 'none';
}

async function init(){
  showScreen('landing');
  renderGenreChips();
  document.getElementById('movieList').innerHTML = '<div class="empty-state" style="grid-column:1/-1;">Loading films…</div>';
  try{
    await loadMovies();
    showBanner('');
  }catch(e){
    showBanner(e.message);
    showMovieLoadError();
  }
  try{
    const me = await api('me');            // restore login after a page refresh
    if(me.user){ await setUser(me.user.name, me.user.id, me.user.email); showScreen('dashboard'); }
  }catch(e){ showBanner(e.message); }
}

/* ---- Catalog: always read live from the database (api.php?action=movies), never from a hardcoded list ---- */
let moviesLoaded = false, moviesSig = '';
async function loadMovies(){
  const data = await api('movies');
  HALLS = data.halls;
  if(data.max_seats) MAX_SEATS = data.max_seats;
  const sig = JSON.stringify(data.movies);
  if(!moviesLoaded || sig !== moviesSig){      // only redraw when the admin actually changed something
    MOVIES = data.movies;
    moviesSig = sig;
    renderMovies();
    renderLandingPosters();
  }
  moviesLoaded = true;
}
function showMovieLoadError(){
  document.getElementById('movieList').innerHTML =
    `<div class="no-results"><strong>Couldn't load films</strong>
       <p>Check that Apache and MySQL are running in XAMPP, then try again.</p>
       <button class="link-btn" onclick="retryMovies()">Try again</button></div>`;
}
async function retryMovies(){
  document.getElementById('movieList').innerHTML = '<div class="empty-state" style="grid-column:1/-1;">Loading films…</div>';
  try{ await loadMovies(); showBanner(''); }
  catch(e){ showBanner(e.message); showMovieLoadError(); }
}
// Pick up the admin's changes while the page is open: when you return to the tab, when you come back to the
// catalog from another screen, and every 30 seconds while you're looking at it. A failed refresh keeps the current list.
function onCatalogScreen(){
  return ['screen-home','screen-landing'].some(id => document.getElementById(id).classList.contains('active'));
}
function refreshMovies(){ if(moviesLoaded) loadMovies().catch(()=>{}); }
setInterval(() => { if(!document.hidden && onCatalogScreen()) refreshMovies(); }, 30000);
document.addEventListener('visibilitychange', () => { if(!document.hidden && onCatalogScreen()) refreshMovies(); });
init();

function switchAuth(mode){
  state.authMode = mode;
  document.getElementById('tabLogin').classList.toggle('active', mode==='login');
  document.getElementById('tabSignup').classList.toggle('active', mode==='signup');
  document.getElementById('signupNameFields').style.display = mode==='signup' ? 'block' : 'none';
  document.getElementById('authSubmit').textContent = mode==='signup' ? 'Create account' : 'Log in';
  document.getElementById('passHint').style.display = mode==='signup' ? 'block' : 'none';
  document.getElementById('authPass').autocomplete = mode==='signup' ? 'new-password' : 'current-password';
  document.getElementById('authError').textContent = '';
}
function requireAuth(target){
  if(state.user){ showScreen(target); }
  else { navigateToAuth(target); }
}
function navigateToAuth(target){
  state.redirectAfterLogin = target || 'dashboard';
  showScreen('auth');
}
async function setUser(name, userId, email){
  state.user = name;
  state.userId = userId;
  state.email = email || '';
  document.getElementById('nameInput').value = '';    // never carry one person's checkout details to the next
  document.getElementById('emailInput').value = '';
  state.reservations = [];
  if(userId){
    try{ state.reservations = await api('reservations'); }catch(e){ showBanner(e.message); }
  }
  document.getElementById('avatarBtn').textContent = name[0].toUpperCase();
  document.getElementById('avatarBtn').style.display = 'flex';
  const guest = !userId;              // guests aren't stored in the database
  document.getElementById('guestBadge').style.display = guest ? '' : 'none';
  document.getElementById('navLogin').style.display = guest ? '' : 'none';   // guests can log in without logging out first
  document.getElementById('avatarBtn').title = guest ? 'Exit guest mode' : 'Log out';
  document.getElementById('navHomePublic').style.display = 'none';
  document.getElementById('navAbout').style.display = 'none';
  document.getElementById('navHome').style.display = '';
  document.getElementById('navDash').style.display = '';
  document.getElementById('navTickets').style.display = guest ? 'none' : '';   // tickets live on the account
}
async function login(guestName){
  const errEl = document.getElementById('authError');
  errEl.textContent = '';
  if(guestName){                       // guests are not stored in the database
    state.justSignedUp = true;
    await setUser(guestName, null);
    showScreen(state.redirectAfterLogin || 'dashboard');
    state.redirectAfterLogin = null;
    return;
  }
  const isSignup = state.authMode === 'signup';
  const lastName = document.getElementById('authLastName').value.trim();
  const firstName = document.getElementById('authFirstName').value.trim();
  const middleName = document.getElementById('authMiddleName').value.trim();
  const email = document.getElementById('authEmail').value.trim();
  const password = document.getElementById('authPass').value;
  if(isSignup && (!lastName || !firstName)){ errEl.textContent = 'Please enter your last name and first name.'; return; }
  if(!email || !password){ errEl.textContent = 'Please enter your email and password.'; return; }
  if(isSignup && password.length < 6){ errEl.textContent = 'Password must be at least 6 characters.'; return; }

  const btn = document.getElementById('authSubmit');
  setBusy(btn, true, isSignup ? 'Creating account…' : 'Logging in…');
  try{
    const res = await api(isSignup ? 'register' : 'login', {method:'POST', body: isSignup
      ? {last_name:lastName, first_name:firstName, middle_name:middleName, email, password}
      : {email, password}});
    state.justSignedUp = isSignup;
    await setUser(res.user.name, res.user.id, res.user.email);
    document.getElementById('authPass').value = '';
    showBanner('');
    showScreen(state.redirectAfterLogin || 'dashboard');
    state.redirectAfterLogin = null;
  }catch(e){
    errEl.textContent = e.message;
  }finally{
    setBusy(btn, false);
  }
}
async function logout(){
  try{ await api('logout', {method:'POST'}); }catch(e){}
  state.user = null;
  state.userId = null;
  state.email = '';
  state.reservations = [];
  state.justSignedUp = false;
  document.getElementById('nameInput').value = '';
  document.getElementById('emailInput').value = '';
  document.getElementById('avatarBtn').style.display = 'none';
  document.getElementById('guestBadge').style.display = 'none';
  document.getElementById('navLogin').style.display = '';
  document.getElementById('navHomePublic').style.display = '';
  document.getElementById('navAbout').style.display = '';
  document.getElementById('navHome').style.display = 'none';
  document.getElementById('navDash').style.display = 'none';
  document.getElementById('navTickets').style.display = 'none';
  showScreen('landing');
}

function renderGenreChips(){
  document.getElementById('genreChips').innerHTML = GENRES.map(g=>`<button class="chip${state.genre===g?' active':''}" onclick="setGenre('${g}')">${g}</button>`).join("");
}
function setGenre(g){
  state.genre = g;
  renderGenreChips();
  renderMovies();
}

/* ---- search ---- */
const esc = s => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
// lowercase + strip accents, so "amelie" finds "Amélie"
const norm = s => String(s).normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();

function setQuery(v){
  state.query = v;
  document.getElementById('searchClear').style.display = v ? '' : 'none';
  renderMovies();
}
function clearSearch(refocus){
  const input = document.getElementById('movieSearch');
  input.value = '';
  setQuery('');
  if(refocus) input.focus();
}
function clearFilters(){
  state.genre = "All";
  renderGenreChips();
  clearSearch(true);
}
function quickGenre(g){            // from the dashboard's "Browse by genre" cards
  clearSearch(false);
  setGenre(g);
  showScreen('home');
}
document.addEventListener('keydown', e => {
  if(e.key === 'Escape' && e.target.id === 'movieSearch' && e.target.value){ e.preventDefault(); clearSearch(false); }
});

function renderMovies(){
  const q = norm(state.query);
  const list = MOVIES.filter(m =>
    (state.genre === "All" || m.genre === state.genre) &&
    (!q || norm(m.title).includes(q)));
  const el = document.getElementById('movieList');
  const count = document.getElementById('resultCount');
  const filtering = q || state.genre !== "All";
  count.textContent = !filtering ? '' : list.length ? `${list.length} film${list.length===1?'':'s'} found` : '';
  if(!list.length){
    el.innerHTML = filtering
      ? `<div class="no-results"><strong>No movies found</strong>
           <p>No movies match your search. Try a different keyword or genre.</p>
           <button class="link-btn" onclick="clearFilters()">Clear search and filters</button></div>`
      : `<div class="empty-state" style="grid-column:1/-1;">No films showing right now. Check back soon.</div>`;
    return;
  }
  el.innerHTML = list.map(m => `
    <div class="movie" onclick="openMovie(${m.id})">
      <div class="poster" style="${posterBg(m)}">${m.poster?'':initials(m.title)}</div>
      <div class="movie-info">
        <h3>${esc(m.title)}</h3>
        <p class="meta">${m.runtime} · ${m.rating}</p>
        <div class="tag-row"><span class="tag genre">${m.genre}</span>${m.dates.slice(0,2).map(d=>`<span class="tag">${fmtDate(d.date)}</span>`).join("")}</div>
      </div>
    </div>`).join("");
}

function renderDashboard(){
  document.getElementById('dashGreeting').textContent = `${state.justSignedUp ? 'Welcome' : 'Welcome back'}, ${state.user}`;
  document.getElementById('guestNote').style.display = (state.user && !state.userId) ? 'block' : 'none';
  const list = state.reservations;
  document.getElementById('reservationCards').innerHTML = list.length ? list.map(r=>`
    <div class="mini-ticket"><h4>${r.title}</h4><p>${fmtDate(r.date)} · ${r.time} · ${r.hall} · Seats ${r.seats}</p>
      <p class="hold-line">Code <strong>${r.code}</strong> · Pay ₱${r.total} at the counter</p>
      <button class="link-btn" onclick="cancelReservation('${r.code}', this)">Cancel reservation</button></div>`).join("")
    : `<div class="empty-state" style="grid-column:1/-1; padding:20px 0;">No reservations yet — browse a film to get started.</div>`;
  document.getElementById('quickGenres').innerHTML = GENRES.filter(g=>g!=="All").map(g=>`
    <div class="quick-card" onclick="quickGenre('${g}')"><strong>${g}</strong></div>`).join("");
}

function openMovie(id){
  state.movie = MOVIES.find(m=>m.id===id);
  document.getElementById('timesPoster').style.cssText = posterBg(state.movie);
  document.getElementById('timesPoster').textContent = state.movie.poster ? '' : initials(state.movie.title);
  document.getElementById('timesTitle').textContent = state.movie.title;
  document.getElementById('timesMeta').textContent = `${state.movie.genre} · ${state.movie.runtime} · ${state.movie.rating}`;
  document.getElementById('timesSynopsis').textContent = state.movie.synopsis;
  renderDateTabs(state.movie.dates[0].date);
  showScreen('movie');
}
function renderDateTabs(selectedDate){
  document.getElementById('dateTabs').innerHTML = state.movie.dates.map(d=>
    `<button class="date-tab${d.date===selectedDate?' active':''}" data-date="${d.date}" onclick="selectDate('${d.date}')">${fmtDate(d.date)}</button>`).join("");
  selectDate(selectedDate);
}
function selectDate(date){
  state.date = date;
  document.querySelectorAll('#dateTabs .date-tab').forEach(b=>b.classList.toggle('active', b.dataset.date === date));
  const day = state.movie.dates.find(d=>d.date===date);
  document.getElementById('timesLabel').textContent = fmtDate(date, true);
  document.getElementById('timeGrid').innerHTML = day.times.map(t=>`
    <button class="time-btn" onclick="pickTime(this,'${t.time}','${t.hall}')">${t.time}<small>${t.hall}</small></button>`).join("");
}
async function pickTime(btn, t, hall){
  state.time = t;
  state.hall = hall;
  const btns = document.querySelectorAll('.time-btn');
  btns.forEach(b=>b.classList.remove('selected'));
  btn.classList.add('selected');
  btns.forEach(b=>b.disabled = true);          // no double-taps while the seat map loads
  setBusy(btn, true, 'Loading seats…');
  try{
    await refreshTaken();
  }catch(e){ showBanner(e.message); return; }
  finally{
    setBusy(btn, false);
    btns.forEach(b=>b.disabled = false);
  }
  showBanner('');
  buildSeatMap();
  showScreen('seats');
}
async function refreshTaken(){
  const res = await api('taken', {params:{movie_id: state.movie.id, date: state.date, time: state.time}});
  state.taken = res.seats;
}

function setSeatNote(msg){ document.getElementById('seatNote').textContent = msg || ''; }
function buildSeatMap(){
  state.seats = [];
  setSeatNote('');
  const spec = HALLS[state.hall] || {rows:6, cols:8};
  const map = document.getElementById('seatMap');
  map.style.setProperty('--cols', spec.cols);                 // lets the CSS size the seats to fit this hall
  document.getElementById('seatsTitle').textContent = state.movie.title;   // which film they're reserving
  document.getElementById('seatsMeta').textContent = `${fmtDate(state.date, true)} · ${state.time}`;
  document.getElementById('hallLabel').textContent = `${state.hall} · ${spec.rows*spec.cols} seats`;
  map.innerHTML = Array.from({length:spec.rows}, (_,i)=>String.fromCharCode(65+i)).map(r=>{
    let cells = "";
    for(let n=1; n<=spec.cols; n++){
      const id = r+n;
      const isTaken = state.taken.includes(id);
      cells += `<div class="seat${isTaken?' taken':''}" data-id="${id}" onclick="toggleSeat(this)"></div>`;
    }
    return `<div class="seat-row"><div class="row-letter">${r}</div>${cells}</div>`;
  }).join("");
  updateSummary();
}
function toggleSeat(el){
  if(el.classList.contains('taken')) return;
  const id = el.dataset.id;
  if(el.classList.contains('selected')){
    el.classList.remove('selected');
    state.seats = state.seats.filter(s=>s!==id);
    setSeatNote('');
  } else {
    if(state.seats.length >= MAX_SEATS){       // same cap the server enforces, caught before checkout
      setSeatNote(`You can reserve up to ${MAX_SEATS} seats at a time. Deselect one to pick another.`);
      return;
    }
    el.classList.add('selected');
    state.seats.push(id);
    setSeatNote('');
  }
  updateSummary();
}
function updateSummary(){
  const bar = document.getElementById('summaryBar');
  const n = state.seats.length;
  if(!document.getElementById('screen-seats').classList.contains('active')){ bar.style.display='none'; return; }
  bar.style.display = 'flex';
  bar.innerHTML = `
    <div class="info">${n} seat${n===1?'':'s'}${n?` (max ${MAX_SEATS})`:''} · ${n?state.seats.sort().join(", "):"choose seats"}</div>
    <div style="display:flex; align-items:center; gap:14px;">
      <span class="price">₱${n*PRICE}</span>
      <button class="cta" ${n?"":"disabled"} onclick="goCheckout()">Continue</button>
    </div>`;
}

function goCheckout(){
  document.getElementById('coTitle').textContent = state.movie.title;
  document.getElementById('coMeta').textContent = `${fmtDate(state.date, true)} · ${state.time} · ${state.hall}`;
  document.getElementById('coSeats').textContent = state.seats.sort().join(", ");
  document.getElementById('coCount').textContent = `${state.seats.length} × ₱${PRICE} = ₱${state.seats.length*PRICE}`;
  document.getElementById('coError').textContent = '';
  // Logged-in users: start from their account name and email (still editable, e.g. booking for a friend).
  const nameEl = document.getElementById('nameInput'), emailEl = document.getElementById('emailInput');
  if(state.userId){
    if(!nameEl.value.trim())  nameEl.value  = state.user;
    if(!emailEl.value.trim()) emailEl.value = state.email;
  }
  showScreen('checkout');
}
async function reserveSeats(btn){
  const errEl = document.getElementById('coError');
  errEl.textContent = '';
  const name = document.getElementById('nameInput').value.trim() || (state.userId ? state.user : '');
  const email = document.getElementById('emailInput').value.trim();
  if(!name){ errEl.textContent = 'Please enter the name for the reservation.'; return; }
  if(!email){ errEl.textContent = 'Please enter your email.'; return; }
  const seats = state.seats.slice().sort();

  setBusy(btn, true, 'Reserving…');
  try{
    const res = await api('reserve', {method:'POST', body:{movie_id: state.movie.id, date: state.date, time: state.time, seats, name, email}});
    document.getElementById('cfTitle').textContent = res.title;
    document.getElementById('cfMeta').textContent = `${fmtDate(res.date, true)} · ${res.time} · ${res.hall}`;
    document.getElementById('cfSeats').textContent = res.seats.join(", ");
    document.getElementById('cfName').textContent = name;
    document.getElementById('cfCode').textContent = res.code;
    document.getElementById('cfTotal').textContent = `₱${res.total}`;
    state.reservations.unshift({code:res.code, title:res.title, date:res.date, time:res.time, hall:res.hall, seats:res.seats.join(", "), status:'reserved', total:res.total});
    showScreen('confirm');
  }catch(e){
    errEl.textContent = e.message;
    if(e.status === 409){              // seats were taken — reload the map
      try{ await refreshTaken(); buildSeatMap(); }catch(_){}
    }
  }finally{
    setBusy(btn, false);
  }
}

async function cancelReservation(code, btn){
  if(!confirm('Cancel this reservation? Your seats will be released.')) return;
  setBusy(btn, true, 'Cancelling…');
  try{
    await api('cancel', {method:'POST', body:{code}});
    state.reservations = state.reservations.filter(r => r.code !== code);
    renderDashboard();
  }catch(e){
    setBusy(btn, false);
    showBanner(e.message);
  }
}

function showScreen(name){
  if(name==='home' || name==='landing') refreshMovies();     // coming back to the catalog: make sure it's current
  document.querySelectorAll('.screen').forEach(s=>s.classList.remove('active'));
  document.getElementById('screen-'+name).classList.add('active');
  document.getElementById('mainEl').className = (name==='auth' || name==='about') ? 'narrow' : '';
  document.getElementById('navHome').classList.toggle('active', name==='home');
  document.getElementById('navDash').classList.toggle('active', name==='dashboard');
  document.getElementById('navHomePublic').classList.toggle('active', name==='landing');
  document.getElementById('navAbout').classList.toggle('active', name==='about');
  document.getElementById('navLogin').classList.toggle('active', name==='auth');

  if(name === 'dashboard') renderDashboard();
  updateSummary();

  if(name === 'checkout'){
    const bar = document.getElementById('summaryBar');
    bar.style.display = 'flex';
    bar.innerHTML = `<div class="info">Pay at the counter</div>
      <div style="display:flex; align-items:center; gap:14px;">
        <span class="price">₱${state.seats.length*PRICE}</span>
        <button class="cta" id="reserveBtn" onclick="reserveSeats(this)">Reserve seats</button>
      </div>`;
  } else if(name !== 'seats'){
    document.getElementById('summaryBar').style.display = 'none';
  }
  window.scrollTo(0,0);
}

function renderLandingPosters(){
  document.getElementById('landingPosters').innerHTML = MOVIES.filter(m=>m.poster).map(m=>`
    <img class="poster-card" src="${m.poster}" alt="${m.title} poster" title="${m.title}" loading="lazy">`).join("");
}

// Enter submits the form you're typing in (log in / sign up, and checkout).
document.addEventListener('keydown', e => {
  if(e.key !== 'Enter' || e.isComposing || !e.target.matches('input')) return;
  const screen = e.target.closest('.screen');
  if(!screen) return;
  if(screen.id === 'screen-auth'){ e.preventDefault(); document.getElementById('authSubmit').click(); }
  else if(screen.id === 'screen-checkout'){ e.preventDefault(); const b = document.getElementById('reserveBtn'); if(b) b.click(); }
});