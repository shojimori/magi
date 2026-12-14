const fs=require('fs'),z=require('zlib'),b=fs.readFileSync('sheet.png'),w=b.readUInt32BE(16),h=b.readUInt32BE(20),d=[]
for(let i=8;i<b.length;){let n=b.readUInt32BE(i);if(b.toString('ascii',i+4,i+8)=='IDAT')d.push(b.subarray(i+8,i+8+n));i+=12+n}
let a=z.inflateSync(Buffer.concat(d)),s=w*3+1
for(let y=0;y<h;y++){let f=a[y*s];for(let j=1;j<s;j++){let i=y*s+j,l=j>3?a[i-3]:0,u=y?a[i-s]:0,c=y&&j>3?a[i-s-3]:0,p=l+u-c,A=Math.abs(p-l),B=Math.abs(p-u),C=Math.abs(p-c);a[i]+=f==4?(A<=B&&A<=C?l:B<=C?u:c):f==3?(l+u)>>1:f==2?u:f?l:0}}
const jpg=require('./jpeg'),W=1920,H=1080,rgb=new Uint8ClampedArray(W*H*3),pi=Math.PI,sin=Math.sin
function frame(c,t){
let zoom=[.1,.11,0,-.09,0,-.1,0,.1,.08,.16,0,.08,-.13,0,-.09,0][c],track=[2,4,6,13].includes(c),u=1-(1-t)**2,
scale=1.004+Math.abs(zoom)*(zoom>0?u:1-u)+(track||c===10?.1:0),
dx=404/scale/W,dy=dx,ox=c%4*418+209-960*dx+(track?32*(t-.5):0),oy=[118,353,588,823][c>>2]-540*dy+(c===10?19*(.5-t):0)
for(let y=0;y<H;y++){let yy=oy+dy*y,q=yy%1,i=(yy|0)*s+1
for(let x=0,p=y*W*3;x<W;x++){let xx=ox+dx*x,m=xx%1,j=i+(xx|0)*3
for(let k=0;k<3;k++,j++)rgb[p++]=(1-q)*(a[j]*(1-m)+a[j+3]*m)+q*(a[j+s]*(1-m)+a[j+s+3]*m)}}
effects(c,t)
return jpg(rgb)}
const font={
'ね':'32 9 29 91/9 35 36 29 9 76 39 42 56 30 70 27 79 32 82 43 81 70 77 81 67 86 56 83 52 77 55 70 64 68 76 71 91 83',
'ぼ':'16 20 12 57 15 86 23 70/38 25 75 21/37 48 85 43/65 24 67 77 63 84 55 87 44 85 39 80 40 73 47 69 59 69 73 74 88 84/78 6 83 15/91 4 96 13',
'う':'33 10 67 17/18 43 44 35 62 34 73 39 77 49 75 62 68 74 55 84 39 90',
'！':'50 11 50 61/50 83 50 86',
'い':'15 20 15 47 20 68 29 81 35 80 45 62/65 24 76 36 83 51 87 69',
'そ':'22 17 71 13 28 49/10 52 89 42 66 45 50 55 44 67 46 77 57 85 74 88',
'げ':'16 17 12 55 16 84 24 68/37 41 88 36/66 14 67 57 64 72 57 82 47 89/78 7 83 17/90 4 95 14',
'お':'10 32 55 26/36 9 36 80 31 86 21 82 13 74 16 65 34 54 55 47 72 47 83 53 87 65 83 76 73 83 58 84/71 17 88 31',
'は':'16 16 12 56 16 85 24 69/36 36 86 31/66 12 68 74 65 83 57 87 46 86 39 81 40 73 47 68 60 68 75 74 89 85',
'よ':'48 10 51 73 48 83 39 87 25 85 18 79 18 72 25 66 39 64 57 68 72 75 85 85/50 34 82 30',
'ひ':'9 27 34 20 23 39 19 57 22 73 31 83 46 86 59 81 66 70 70 50 67 18 77 37 91 51',
'と':'32 11 42 46/79 26 46 43 28 56 22 67 25 78 37 84 58 85 81 82',
'く':'69 10 28 46 28 52 50 69 72 90',
'ち':'12 30 78 23/42 9 29 59 47 49 66 47 78 51 84 60 83 71 75 80 61 86 36 88',
'。':'22 69 30 72 33 80 30 88 22 91 14 88 11 80 14 72 22 69',
'シ':'22 14 43 25/11 39 32 50/20 85 44 78 65 64 79 48 89 30',
'ャ':'32 31 49 90/12 56 83 39 67 64',
'キ':'16 34 79 24/10 62 89 50/41 9 56 90',
'ッ':'17 42 26 61/42 35 49 54/82 36 76 56 68 70 54 82 38 89',
'さ':'11 34 45 31 84 22/45 9 57 36 76 60 56 56/26 55 20 66 22 76 33 83 51 86 71 85',
'あ':'11 28 74 22/41 9 35 48 37 70 44 86/68 35 60 55 47 71 31 82 20 84 13 78 14 67 22 55 36 46 52 42 69 42 82 48 88 60 86 72 78 82 64 89',
'、':'12 70 29 88',
'今':'7 43 29 29 50 8 72 30 93 42/33 40 66 40/17 59 79 59 55 93',
'日':'20 92 20 12 80 12 80 92/21 48 79 48/21 85 79 85',
'も':'13 26 35 31 66 30/12 52 33 58 63 57/48 8 37 66 39 79 48 86 65 87 78 82 84 72 83 61 77 50',
'缶':'27 9 11 34/23 20 83 20/8 49 92 49/49 21 49 84/16 64 16 85 84 85 84 64 84 92',
'コ':'16 24 82 24 82 83/15 77 81 77','ー':'10 50 90 50','ヒ':'21 15 21 69 25 78 35 82 81 82/22 47 54 39 80 28',
S:'82 21 69 13 35 13 21 21 18 34 26 44 71 56 82 66 80 79 67 88 33 88 17 78',U:'17 12 17 68 23 81 36 88 64 88 77 81 83 68 83 12',N:'18 88 18 12 82 88 82 12'}
const navy=[12,36,73],white=[255,255,255],gold=[255,194,49]
function line(x,y,X,Y,r,col,alpha=1){
let dx=X-x,dy=Y-y,L=dx*dx+dy*dy||1
for(let j=Math.max(0,Math.floor(Math.min(y,Y)-r-1));j<=Math.min(1079,Math.max(y,Y)+r+1);j++)
for(let i=Math.max(0,Math.floor(Math.min(x,X)-r-1));i<=Math.min(1919,Math.max(x,X)+r+1);i++){
let u=Math.max(0,Math.min(1,((i-x)*dx+(j-y)*dy)/L)),d=(i-x-dx*u)**2+(j-y-dy*u)**2
if(d>(r+1)**2)continue
let f=alpha*Math.min(1,r+1-Math.sqrt(d)),p=(j*W+i)*3
for(let k=0;k<3;k++)rgb[p+k]+=(col[k]-rgb[p+k])*f}}
function title(str,x,y,size,col=white,border=navy,weight=5){
for(let m of [1,0]){let l=x
for(let ch of str){let k=size/100
for(let path of font[ch].split('/')){let pts=path.split(' ').map(Number)
for(let i=0;i<pts.length-2;i+=2)line(l+k*pts[i],y+k*pts[i+1],l+k*pts[i+2],y+k*pts[i+3],k*(weight+4*m),m?border:col)}
l+=size*('、。'.includes(ch)?.46:1.04)}}}
function effects(c,t){
if([1,2,3,4].includes(c))for(let i=0;i<45;i++){let a=i*2.4,k=(t*5+i*.73)%1,x=Math.cos(a)*1100,y=sin(a)*660;line(960+x,540+y,960+x*(.65+.35*k),540+y*(.65+.35*k),2+i%4,white,.65*(1-k))}
if([3,5,8,9,12,13,14,15].includes(c))for(let i=0;i<25;i++){
let x=(i*733+157)%1920,y=(i*379+1100-180*t)%1080,k=Math.max(0,sin(t*10+i*1.8))**4
if(x>380&&x<1570&&c!==8&&c!==15)continue
let r=(18+i%4*12)*k
if(r>1){line(x-r,y,x+r,y,2,white,k);line(x,y-r*1.4,x,y+r*1.4,2,white,k);line(x,y,x,y,r*.15,white,k)}}
let str=({1:'ねぼう！',4:'いそげ！',6:'おはよう！',10:'ひとくち。',12:'シャキッ！'})[c]
if(str){let n=104+12*sin(Math.min(1,t*6)*pi);title(str,960-n*str.length*.52,885,n,c===12?gold:white)}
if(c===15){title('さあ、今日も。',860,365,159,navy,white,5.4);line(882,562,882+825*Math.min(1,t*3),562,5,gold);title('缶コーヒー',954,637,75,navy,white);title('SUN',1380,622,96,navy,white,8)}
if([3,12,15].includes(c)&&t<.2){let k=1-(1-t*5)**2*.85;for(let i=0;i<rgb.length;i++)rgb[i]=255+(rgb[i]-255)*k}
}
let start=fs.readFileSync('plan','utf8').trim().split('\n').map(x=>parseInt(x)).concat(30)
for(let c=+process.argv[2];c<+process.argv[3];c++){let n=(start[c+1]-start[c])*12
for(let i=0;i<n;i++)fs.writeFileSync('frames/'+(start[c]*12+i)+'.jpg',frame(c,i/(n-1)))}
