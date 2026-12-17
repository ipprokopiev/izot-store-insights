/* One chart panel for the PWA and WordPress. No external chart library. */
(function () {
	'use strict';
	const colors = ['#167a87','#5973d9','#d27a27','#a35bbc','#28815b','#8893a1'];
	const esc = s => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
	window.IZOTGraphs = function (root, cfg) {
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
		state.view = state.view || 'sales';
		state.metric = state.metric || 'total';
		state.hidden = state.hidden || {};
		const buttons = (keys, texts, active) => keys.map((k,i) => '<button type="button" data-iz="'+k+'" aria-pressed="'+(k===active)+'">'+texts[i]+'</button>').join('');
		const delta = x => x == null ? '' : ' <small class="'+(x<0?'negative':'positive')+'">'+(x>0?'+':'')+num(x)+'%</small>';
		function render() {
			const tick = ++seq, view = state.view, group = views.indexOf(view)<2 ? 'main' : view;
			root.innerHTML = '<div class="iz-head"><strong>'+tr('Графики','Charts')+'</strong><select aria-label="'+tr('Период','Period')+'">'+periods.map((v,i)=>'<option value="'+v+'" '+(v===period?'selected':'')+'>'+periodsText[i]+'</option>').join('')+'</select></div><div class="iz-tabs">'+buttons(views,names,view)+'</div><div class="iz-body" aria-live="polite">…</div>';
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
							[ num(s.orders)+delta(s.orders_d), num(s.visitors), s.conversion==null?'—':num(s.conversion)+'%' ].map((v,i)=>'<div>'+[labels[2],labels[0],tr('Конверсия','Conversion')][i]+'<b>'+v+'</b></div>').join('')+'</div>';
						lines=[{name:titles[metrics.indexOf(m)],values:ch.series[m],money:true}];
					} else {
						lines=['visitors','views','orders','revenue'].map((k,i)=>({name:labels[i],values:t[k],total:i===3?t.totals[k]:num(t.totals[k]),right:i>1,bar:i===2,money:i===3}));
					}
				}
				const off = state.hidden[view] || (state.hidden[view]=view==='traffic'?[3]:[]);
				if (lines.length>1) html+='<div class="iz-legend">'+lines.map((l,i)=>'<button type="button" data-iz="'+i+'" style="--ink:'+colors[i]+'" aria-pressed="'+!off.includes(i)+'">'+esc(l.name)+'<b>'+esc(l.total)+'</b></button>').join('')+'</div>';
				box.innerHTML=html+'<div class="iz-plot" tabindex="0" role="group" aria-label="'+names[views.indexOf(view)]+'"></div><div class="iz-dates"></div><div class="iz-tip"></div>';
				const plot=box.querySelector('.iz-plot'), n=dates.length;
				const visible=lines.filter((l,i)=>!off.includes(i));
				const max=right=>Math.max(1,...visible.filter(l=>!!l.right===right).map(l=>Math.max(...l.values)));
				const left=max(false), right=max(true), x=i=>(i+.5)*100/n;
				let dots='', svg='<svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-hidden="true">';
				for(let j=0;j<=4;j++) svg+='<path d="M0 '+j*25+'H100" stroke="currentColor" opacity=".14" vector-effect="non-scaling-stroke"/>';
				lines.map((l,i)=>i).sort((a,b)=>Number(!!lines[b].bar)-Number(!!lines[a].bar)).forEach(i=>{
					const l=lines[i];
					if(off.includes(i))return;
					const y=v=>100-Number(v)*100/(l.right?right:left);
					const path=l.values.map((v,k)=>(k?'L':'M')+x(k).toFixed(2)+' '+y(v).toFixed(2)).join(' ');
					if(l.bar) l.values.forEach((v,k)=>{if(v)svg+='<rect x="'+(x(k)-29/n)+'" y="'+y(v)+'" width="'+58/n+'" height="'+(100-y(v))+'" fill="'+colors[i]+'" opacity=".65"/>';});
					else {
						if(i===0)svg+='<path d="'+path+' L'+x(n-1)+' 100 L'+x(0)+' 100Z" fill="'+colors[i]+'" opacity=".11"/>';
						svg+='<path d="'+path+'" stroke="'+colors[i]+'" stroke-width="2.4" fill="none" vector-effect="non-scaling-stroke"/>';
						if(n<=14)l.values.forEach((v,k)=>{dots+='<em style="left:'+x(k)+'%;top:'+y(v)+'%;background:'+colors[i]+'"></em>';});
					}
				});
				const axis=r=>{
					const axisLines=visible.filter(v=>!!v.right===r), l=axisLines[0];
					return l ? (axisLines.length>1 ? tr('Брой','Count') : esc(l.name))+' · '+esc(l.money?money(r?right:left):num(r?right:left)) : '';
				};
				plot.innerHTML='<div class="iz-axis"><span>'+axis(false)+'</span><span>'+axis(true)+'</span></div>'+svg+'</svg>'+dots+'<i></i>';
				const marks=n<3?dates:[dates[0],dates[Math.floor((n-1)/2)],dates[n-1]];
				box.querySelector('.iz-dates').innerHTML=marks.map(v=>'<span>'+esc(v)+'</span>').join('');
				let index=n-1;
				function show(k) {
					index=Math.min(n-1,Math.max(0,k));
					plot.querySelector('i').style.left=x(index)+'%';
					box.querySelector('.iz-tip').innerHTML='<b>'+esc(tips[index])+'</b>'+lines.map((l,i)=>'<span style="--ink:'+colors[i]+'">'+esc(l.name)+' <strong>'+esc(l.money?money(l.values[index]):num(l.values[index]))+'</strong></span>').join('');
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
				const rows=d[k], total=rows.reduce((s,r)=>s+r[1],0);
				let angle=0;
				const pie=rows.map((r,i)=>{const a=angle;angle+=360*r[1]/total;return colors[i]+' '+a+'deg '+angle+'deg';}).join(',');
				return '<div><strong>'+labels[j]+'</strong><div class="iz-pie" style="background:conic-gradient('+(pie||'#ddd,#ddd')+')"><b>'+num(total)+'</b></div>'+rows.map(([v,c],i)=>'<div class="iz-key" style="--ink:'+colors[i]+'"><span>'+esc(v===null?tr('Други','Other'):!v?tr('Неизвестно','Unknown'):Object.prototype.hasOwnProperty.call(translate,v)?translate[v]:v)+'</span><b>'+num(c)+' · '+num(Math.round(100*c/total))+'%</b></div>').join('')+'</div>';
			}).join('')+'</div>';
		}
		function funnel(box,values) {
			const names=bg?['Посетители','Прегледали продукт','Добавили в количката','Стигнали до касата','Поръчали']:['Visitors','Viewed product','Added to cart','Checkout','Ordered'];
			box.innerHTML=values.map((v,i)=>'<div class="iz-step">'+names[i]+'<b>'+num(v)+'</b><i style="width:'+100*v/Math.max(1,...values)+'%;background:'+colors[i]+'"></i></div>').join('');
		}
		root.onclick=e=>{
			const b=e.target.closest('[data-iz]');if(!b)return;
			const k=b.dataset.iz;
			if(views.includes(k))state.view=k;
			else if(metrics.includes(k))state.metric=k;
			else if(k!=='retry'){
				let off=state.hidden[state.view], i=Number(k);
				if(off.includes(i)){
					off=off.filter(v=>v!==i);
					if(state.view==='traffic'&&i>=2)off.push(i===2?3:2);
				}else if(off.length+1<root.querySelectorAll('.iz-legend button').length)off.push(i);
				state.hidden[state.view]=off;
			}
			render();
			root.querySelector('[data-iz="'+k+'"]')?.focus({preventScroll:true});
		};
		root.onchange=e=>{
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
	if(cfg&&el)window.IZOTGraphs(el,{locale:cfg.locale,request:(group,period)=>{
		const url=new URL(cfg.url,location.href);
		url.searchParams.set('group',group);url.searchParams.set('period',period);
		return fetch(url,{headers:{'X-WP-Nonce':cfg.nonce},credentials:'same-origin',cache:'no-store'}).then(r=>{if(!r.ok)throw Error();return r.json();});
	}});
})();
