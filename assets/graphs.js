/* One chart panel for the PWA and WordPress. No external chart library. */
(function () {
	'use strict';
	const palette = ['#167a87','#5973d9','#d27a27','#a35bbc','#28815b','#8893a1'];
	const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
	window.IZOTGraphs = function (root, cfg) {
		const colors = cfg.compact ? palette.map((c,i)=>'var(--chart-'+i+','+c+')') : palette;
		const bg = /^bg/i.test(cfg.locale), tr = (a,b) => bg ? a : b;
		const periods = ['today','24h','7','30','90','365','month','year'];
		const periodsText = bg ? ['Днес','24 часа','7 дни','30 дни','90 дни','365 дни','Този месец','Тази година'] : ['Today','24 hours','7 days','30 days','90 days','365 days','This month','This year'];
		const views = ['sales','traffic','audience','funnel','seo'];
		const names = bg ? ['Продажби','Трафик','Аудитория','Покупки','Google'] : ['Sales','Traffic','Audience','Funnel','Google'];
		const labels = bg ? ['Посетители','Прегледи','Поръчки','Приходи'] : ['Visitors','Page views','Orders','Revenue'];
		const metrics = ['total','gross','net'], titles = bg ? ['Общо','Бруто','Нето'] : ['Total','Gross','Net'];
		const state = cfg.state || {}, fmt = new Intl.NumberFormat(cfg.locale,{maximumFractionDigits:2});
		const num = v => fmt.format(v);
		let period = cfg.period || 'today', seq = 0;
		if(!cfg.change) {
			try {
				const remembered=sessionStorage.getItem('iz-graph-period');
				if(periods.includes(remembered))period=remembered;
			} catch(ignore) {}
		}
		const cache = new Map();
		if (cfg.data) cache.set('main'+period, {promise:Promise.resolve(cfg.data),until:Infinity});
		const groups = {
			views:names, sales:titles, summary:[labels[2],labels[0],tr('Конверсия','Conversion')],
			traffic:labels, audience:bg?['Устройство','Браузър','Операционна система','Език','Канал']:['Device','Browser','Operating system','Language','Channel'],
			funnel:bg?['Посетители','Прегледали продукт','Добавили в количката','Стигнали до касата','Поръчали']:['Visitors','Viewed product','Added to cart','Checkout','Ordered'],
			seo:bg?['Кликове','Импресии']:['Clicks','Impressions']
		};
		function defaults() {
			const p={style:'auto'};
			for(const key in groups) p[key]=groups[key].map((_,i)=>i);
			return p;
		}
		let prefs=cfg.charts || defaults();
		function apply(p) {
			prefs=p;
			if(!p.views.includes(views.indexOf(state.view))) state.view=views[p.views[0]];
			if(!p.sales.includes(metrics.indexOf(state.metric))) state.metric=metrics[p.sales[0]];
			state.hidden={};
		}
		apply(prefs);
		function settings() {
			const dlg=document.createElement('dialog');
			dlg.className='iz-chart-settings';
			dlg.setAttribute('aria-labelledby','iz-chart-title');
			const styles={auto:tr('Автоматична','Automatic'),line:tr('Линейна','Line'),area:tr('Площна','Area'),bar:tr('Стълбовидна','Columns')};
			function fill(p) {
				dlg.innerHTML='<form><header><strong id="iz-chart-title">'+tr('Моите графики','My charts')+'</strong><button type="button" data-close>'+tr('Отказ','Cancel')+'</button></header>'+
					'<label>'+tr('Вид на графиката','Chart type')+'<select name="style">'+Object.keys(styles).map(k=>'<option value="'+k+'" '+(k===p.style?'selected':'')+'>'+styles[k]+'</option>').join('')+'</select></label>'+
					'<p>'+tr('Видът важи за продажби, трафик и Google. Изборът се запазва за този профил на компютъра и телефона.','Type applies to sales, traffic and Google. Selections are shared across your devices.')+'</p>'+
					Object.keys(groups).map(k=>'<fieldset data-group="'+k+'"><legend>'+(k==='views'?tr('Раздели','Sections'):k==='summary'?tr('Обобщение на продажбите','Sales summary'):names[views.indexOf(k)])+'</legend>'+
						groups[k].map((v,i)=>'<label><input type="checkbox" name="'+k+'" value="'+i+'" '+(p[k].includes(i)?'checked':'')+'>'+esc(v)+'</label>').join('')+'</fieldset>').join('')+
					'<footer><div role="alert"></div><button type="button" data-reset>'+tr('По подразбиране','Defaults')+'</button><button type="submit">'+tr('Запази','Save')+'</button></footer></form>';
				sync();
			}
			function checked(k) {
				return Array.from(dlg.querySelectorAll('input[name="'+k+'"]:checked'),el=>Number(el.value));
			}
			function sync() {
				const enabled=checked('views');
				for(const k in groups) if(k!=='views') dlg.querySelector('[data-group="'+k+'"]').hidden=!enabled.includes(k==='summary'?0:views.indexOf(k));
			}
			let saving=false;
			dlg.onchange=sync;
			dlg.onclick=e=>{
				if(saving)return;
				if(e.target.hasAttribute('data-close'))dlg.close();
				if(e.target.hasAttribute('data-reset'))fill(defaults());
			};
			dlg.oncancel=e=>{if(saving)e.preventDefault();};
			dlg.onsubmit=async e=>{
				e.preventDefault();
				if(saving)return;
				const next={style:dlg.querySelector('select').value}, error=dlg.querySelector('[role=alert]');
				for(const k in groups) {
					const field=dlg.querySelector('[data-group="'+k+'"]');
					next[k]=checked(k);
					if(!next[k].length && k!=='summary') {
						if(field.hidden){next[k]=prefs[k];continue;}
						error.textContent=field.querySelector('legend').textContent+' · '+tr('Избери поне една опция','Select at least one option');
						field.querySelector('input').focus();
						return;
					}
				}
				saving=true;
				error.textContent=tr('Записване…','Saving…');
				dlg.querySelectorAll('button,input,select').forEach(el=>el.disabled=true);
				try {
					const saved=await cfg.save(next);
					apply(saved);
					dlg.close();
					render();
					root.querySelector('[data-settings]').focus({preventScroll:true});
				} catch(err) {
					error.textContent=tr('Неуспешен запис. Опитай пак.','Save failed. Try again.');
					dlg.querySelectorAll('button,input,select').forEach(el=>el.disabled=false);
				} finally { saving=false; }
			};
			fill(prefs);
			dlg.onclose=()=>dlg.remove();
			document.body.appendChild(dlg);
			dlg.showModal();
		}
		const buttons = (keys, texts, active) => keys.map((k,i) => !prefs[keys===views?'views':'sales'].includes(i)?'':'<button type="button" data-iz="'+k+'" aria-pressed="'+(k===active)+'">'+texts[i]+'</button>').join('');
		const delta = x => x == null ? '' : ' <small class="'+(x<0?'negative':'positive')+'">'+(x>0?'+':'')+num(x)+'%</small>';
		function render() {
			const tick = ++seq, view = state.view, group = views.indexOf(view)<2 ? 'main' : view;
			root.innerHTML = '<div class="iz-head"><strong>'+tr('Графики','Charts')+'</strong><button type="button" data-settings>'+tr('Настройки','Settings')+'</button><select aria-label="'+tr('Период','Period')+'">'+periods.map((v,i)=>'<option value="'+v+'" '+(v===period?'selected':'')+'>'+periodsText[i]+'</option>').join('')+'</select></div><div class="iz-tabs">'+buttons(views,names,view)+'</div><div class="iz-body" aria-live="polite">…</div>';
			if(cfg.compact) {
				const picker=document.createElement('select');
				picker.className='iz-view-picker';
				picker.setAttribute('aria-label',tr('Графика','Chart'));
				views.forEach((v,i)=>{
					if(prefs.views.includes(i))picker.add(new Option(names[i],v,false,v===view));
				});
				root.querySelector('.iz-head strong').replaceWith(picker);
				root.querySelector('.iz-head select:not(.iz-view-picker)').remove();
				root.querySelector('.iz-tabs').remove();
			}
			const box = root.querySelector('.iz-body'), key = group+period;
			if (!cache.has(key) || cache.get(key).until<Date.now()) {
				cache.set(key,{promise:cfg.request(group,period),until:Date.now()+(group==='main'?60000:300000)});
			}
			cache.get(key).promise.then(d => {
				if (seq !== tick || !root.isConnected) return;
				if (view==='audience') return audience(box,d);
				if (view==='funnel') return funnel(box,d.steps);
				let lines, dates, tips, html='', money;
				if (view==='seo') {
					html = '<p>'+tr('Целият сайт · минимум 7 дни · Google публикува с 2–3 дни закъснение.','Whole site · minimum 7 days · Google data is delayed 2–3 days.')+'</p>';
					if (!d.impressions.some(Boolean)) { box.innerHTML=html+tr('Няма данни от Search Console.','No Search Console data.'); return; }
					dates=tips=d.labels;
					lines=[d.clicks,d.impressions].map((values,i)=>({name:(bg?['Кликове','Импресии']:['Clicks','Impressions'])[i],values,total:num(values.reduce((a,b)=>a+b,0)),right:i===1}));
				} else {
					const s=d.sales, t=d.traffic, ch=s.chart;
					dates=ch.labels; tips=ch.tips;
					const currency=new Intl.NumberFormat(cfg.locale,{style:'currency',currency:ch.currency});
					money=x=>currency.format(x);
					if (view==='sales') {
						const m=state.metric;
						html='<div class="iz-tabs">'+buttons(metrics,titles,m)+'</div><div class="iz-total">'+esc(s.metrics[m].value)+delta(s.metrics[m].d)+'</div><div class="iz-summary">'+
							[ num(s.orders)+delta(s.orders_d), num(s.visitors), s.conversion==null?'—':num(s.conversion)+'%' ].map((v,i)=>!prefs.summary.includes(i)?'':'<div>'+groups.summary[i]+'<b>'+v+'</b></div>').join('')+'</div>';
						lines=[{name:titles[metrics.indexOf(m)],values:ch.series[m],money:true}];
					} else {
						lines=['visitors','views','orders','revenue'].map((k,i)=>({name:labels[i],values:t[k],total:i===3?t.totals[k]:num(t.totals[k]),right:i===3,bar:i===2,money:i===3}));
					}
				}
				const allowed = i=>view==='sales'||prefs[view].includes(i);
				const off = state.hidden[view] || (state.hidden[view]=[]);
				const active = i=>allowed(i)&&!off.includes(i);
				if(prefs.style!=='auto')lines.forEach(l=>l.bar=prefs.style==='bar');
				if (lines.length>1) html+='<div class="iz-legend">'+lines.map((l,i)=>!allowed(i)?'':'<button type="button" data-iz="'+i+'" style="--ink:'+colors[i]+'" aria-pressed="'+!off.includes(i)+'">'+esc(l.name)+'<b>'+esc(l.total)+'</b></button>').join('')+'</div>';
				box.innerHTML=html+'<div class="iz-plot" tabindex="0" role="group" aria-label="'+names[views.indexOf(view)]+'"></div><div class="iz-dates"></div><div class="iz-tip"></div>';
				const summary=box.querySelector('.iz-summary');
				if(cfg.compact && summary)box.appendChild(summary);
				const plot=box.querySelector('.iz-plot'), n=dates.length;
				const visible=lines.filter((l,i)=>active(i)), bars=visible.filter(l=>l.bar);
				// Give orders a separate scale when overlaid on larger traffic counts.
				const orders=view==='traffic' && active(2) && (active(0)||active(1)) ? lines[2] : null;
				const orderMax=orders ? Math.max(1,...orders.values)*2 : 0;
				const orderAxis=orders ? '<span class="iz-order-axis">'+esc(orders.name)+' · 0–'+num(orderMax)+'</span>' : '';
				const shared=visible.filter(l=>l!==orders);
				const max=right=>Math.max(1,...shared.filter(l=>!!l.right===right).map(l=>Math.max(...l.values)));
				const left=max(false), right=max(true), x=i=>(i+.5)*100/n;
				let dots='', svg='<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">';
				for(let j=0;j<=4;j++) svg+='<path d="M0 '+j*25+'H100" stroke="currentColor" opacity=".14" vector-effect="non-scaling-stroke"/>';
				lines.map((l,i)=>i).sort((a,b)=>Number(!!lines[b].bar)-Number(!!lines[a].bar)).forEach(i=>{
					const l=lines[i];
					if(!active(i))return;
					const scale=l===orders?orderMax:(l.right?right:left);
					const y=v=>100-Number(v)*100/scale;
					const path=l.values.map((v,k)=>(k?'L':'M')+x(k).toFixed(2)+' '+y(v).toFixed(2)).join(' ');
					if(l.bar) l.values.forEach((v,k)=>{
						const width=80/n/bars.length;
						if(v)svg+='<rect x="'+(x(k)-40/n+bars.indexOf(l)*width)+'" y="'+y(v)+'" width="'+width*.9+'" height="'+(100-y(v))+'" fill="'+colors[i]+'" opacity=".65"/>';});
					else {
						if(prefs.style==='area'||(prefs.style==='auto'&&l===visible[0]))svg+='<path d="'+path+' L'+x(n-1)+' 100 L'+x(0)+' 100Z" fill="'+colors[i]+'" opacity=".11"/>';
						svg+='<path d="'+path+'" stroke="'+colors[i]+'" stroke-width="2.4" fill="none" vector-effect="non-scaling-stroke"/>';
						if(n<=14)l.values.forEach((v,k)=>{dots+='<em style="left:'+x(k)+'%;top:'+y(v)+'%;background:'+colors[i]+'"></em>';});
					}
				});
				const axis=r=>{
					const axisLines=shared.filter(v=>!!v.right===r), l=axisLines[0];
					return l ? (axisLines.length>1 ? tr('Брой','Count') : esc(l.name))+' · '+esc(l.money?money(r?right:left):num(r?right:left)) : '';
				};
				plot.innerHTML='<div class="iz-axis"><span>'+axis(false)+'</span>'+orderAxis+'<span>'+axis(true)+'</span></div>'+svg+'</svg>'+dots+'<i></i>';
				const marks=n<3?dates:[dates[0],dates[Math.floor((n-1)/2)],dates[n-1]];
				box.querySelector('.iz-dates').innerHTML=marks.map(v=>'<span>'+esc(v)+'</span>').join('');
				let index=n-1;
				function show(k) {
					index=Math.min(n-1,Math.max(0,k));
					plot.querySelector('i').style.left=x(index)+'%';
					box.querySelector('.iz-tip').innerHTML='<b>'+esc(tips[index])+'</b>'+lines.map((l,i)=>!active(i)?'':'<span style="--ink:'+colors[i]+'">'+esc(l.name)+' <strong>'+esc(l.money?money(l.values[index]):num(l.values[index]))+'</strong></span>').join('');
				}
				plot.onpointerdown=plot.onpointermove=e=>{const r=plot.getBoundingClientRect();show(Math.floor((e.clientX-r.left)*n/r.width));};
				plot.onkeydown=e=>{if(['ArrowLeft','ArrowRight'].includes(e.key)){e.preventDefault();show(index+(e.key==='ArrowLeft'?-1:1));}};
				show(index);
			}).catch(()=>{
				cache.delete(key);
				if(tick===seq)box.innerHTML='<button type="button" data-iz="retry">'+tr('Грешка при зареждане. Опитай пак','Loading failed. Retry')+'</button>';
			});
		}
		function audience(box,d) {
			const labels=bg?['Устройство','Браузър','Операционна система','Език','Канал']:['Device','Browser','Operating system','Language','Channel'];
			const translate=bg?{mobile:'Телефон',desktop:'Компютър',tablet:'Таблет',unknown:'Неизвестно','(none)':'Директен',organic:'Търсачка',social:'Социални мрежи',referral:'Друг сайт',cpc:'Платена реклама',email:'Имейл'}:{};
			box.innerHTML='<div class="iz-grid">'+['device','browser','os','language','medium'].map((k,j)=>{
				if(!prefs.audience.includes(j))return '';
				const rows=d[k], total=rows.reduce((s,r)=>s+r[1],0);
				let angle=0;
				const pie=rows.map((r,i)=>{const a=angle;angle+=360*r[1]/total;return colors[i]+' '+a+'deg '+angle+'deg';}).join(',');
				return '<div><strong>'+labels[j]+'</strong><div class="iz-pie" style="background:conic-gradient('+(pie||'#ddd,#ddd')+')"><b>'+num(total)+'</b></div>'+rows.map(([v,c],i)=>'<div class="iz-key" style="--ink:'+colors[i]+'"><span>'+esc(v===null?tr('Други','Other'):!v?tr('Неизвестно','Unknown'):Object.prototype.hasOwnProperty.call(translate,v)?translate[v]:v)+'</span><b>'+num(c)+' · '+num(Math.round(100*c/total))+'%</b></div>').join('')+'</div>';
			}).join('')+'</div>';
		}
		function funnel(box,values) {
			const names=bg?['Посетители','Прегледали продукт','Добавили в количката','Стигнали до касата','Поръчали']:['Visitors','Viewed product','Added to cart','Checkout','Ordered'];
			box.innerHTML=values.map((v,i)=>!prefs.funnel.includes(i)?'':'<div class="iz-step">'+names[i]+'<b>'+num(v)+'</b><i style="width:'+100*v/Math.max(1,...values)+'%;background:'+colors[i]+'"></i></div>').join('');
		}
		root.onclick=e=>{
			if(e.target.closest('[data-settings]'))return settings();
			const b=e.target.closest('[data-iz]');if(!b)return;
			const k=b.dataset.iz;
			if(views.includes(k))state.view=k;
			else if(metrics.includes(k))state.metric=k;
			else if(k!=='retry'){
				let off=state.hidden[state.view], i=Number(k);
				if(off.includes(i)){
					off=off.filter(v=>v!==i);
				}else if(off.length+1<root.querySelectorAll('.iz-legend button').length)off.push(i);
				state.hidden[state.view]=off;
			}
			render();
			root.querySelector('[data-iz="'+k+'"]')?.focus({preventScroll:true});
		};
		root.onchange=e=>{
			if(e.target.classList.contains('iz-view-picker')) {
				state.view=e.target.value;
				render();
				root.querySelector('.iz-view-picker').focus({preventScroll:true});
				return;
			}
			period=e.target.value;
			if(cfg.change)cfg.change(period);
			else {
				try { sessionStorage.setItem('iz-graph-period',period); } catch(ignore) {}
				render();
			}
		};
		render();
	};
	const cfg=window.IZOT_GRAPHS, el=document.getElementById('iz-graphs');
	if(cfg&&el)window.IZOTGraphs(el,{locale:cfg.locale,charts:cfg.charts,
		save:async settings=>{
			const response=await fetch(cfg.settingsUrl,{method:'POST',credentials:'same-origin',headers:{'X-WP-Nonce':cfg.nonce,'Content-Type':'application/json'},body:JSON.stringify(settings)});
			if(!response.ok)throw Error();
			return response.json();
		},request:(group,period)=>{
		const url=new URL(cfg.url,location.href);
		url.searchParams.set('group',group);url.searchParams.set('period',period);
		return fetch(url,{headers:{'X-WP-Nonce':cfg.nonce},credentials:'same-origin',cache:'no-store'}).then(r=>{if(!r.ok)throw Error();return r.json();});
	}});
})();
